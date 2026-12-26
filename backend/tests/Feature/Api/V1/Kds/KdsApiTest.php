<?php

use App\Enums\Role;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\KdsStation;
use App\Models\KdsStationRoute;
use App\Models\KdsTicket;
use App\Models\KdsTicketEvent;
use App\Models\KdsTicketItem;
use App\Models\KdsTicketItemVoid;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Outlet;
use App\Models\OutletPrinter;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\PrintStationRoute;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\UserOutlet;
use App\Models\VariantRecipe;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();
    $this->manager->update(['pin_code' => app('hash')->make('123456')]);
    $this->admin->update(['pin_code' => app('hash')->make('123456')]);

    $this->kitchen = User::factory()->create(['role' => Role::Kitchen->value]);
    UserOutlet::factory()->create([
        'user_id' => $this->kitchen->id,
        'outlet_id' => $this->outlet->id,
        'is_primary' => true,
    ]);
    UserOutlet::factory()->create([
        'user_id' => $this->cashier->id,
        'outlet_id' => $this->outlet->id,
        'is_primary' => true,
    ]);

    $this->bo = function (string $method, string $url, array $payload = [], array $headers = [], ?User $actor = null) {
        $this->flushHeaders();
        Sanctum::actingAs($actor ?? $this->admin);

        return $this->withHeaders($headers)->{$method.'Json'}($url, $payload);
    };

    $this->pos = function (string $method, string $url, array $payload = [], array $headers = [], ?User $actor = null) {
        $this->flushHeaders();
        Sanctum::actingAs($actor ?? $this->cashier);

        return $this->withHeaders($headers)->{$method.'Json'}($url, $payload);
    };

    $this->makePrinter = function (array $overrides = []): OutletPrinter {
        return OutletPrinter::query()->create(array_merge([
            'outlet_id' => $this->outlet->id,
            'name' => 'KDS Printer '.Str::random(4),
            'connection_type' => OutletPrinter::CONNECTION_NETWORK,
            'host' => '192.168.1.50',
            'port' => 9100,
            'usb_path' => null,
            'chars_per_line' => 32,
            'supports_cash_drawer' => true,
            'is_active' => true,
            'version' => 1,
        ], $overrides));
    };

    $this->makeStation = function (array $overrides = []): KdsStation {
        return KdsStation::query()->create(array_merge([
            'outlet_id' => $this->outlet->id,
            'code' => 'kitchen-'.Str::lower(Str::random(5)),
            'name' => 'Dapur '.Str::random(3),
            'role' => KdsStation::ROLE_KITCHEN,
            'linked_printer_id' => null,
            'warning_minutes' => 10,
            'overdue_minutes' => 15,
            'recall_window_minutes' => 120,
            'sound_enabled' => true,
            'is_default_for_role' => false,
            'is_active' => true,
            'version' => 1,
        ], $overrides));
    };

    $area = DiningArea::factory()->create([
        'outlet_id' => $this->outlet->id,
        'name' => 'KDS Area '.Str::random(4),
    ]);

    $this->tables = collect(range(1, 6))->map(function (int $index) use ($area): DiningTable {
        return DiningTable::factory()->create([
            'outlet_id' => $this->outlet->id,
            'dining_area_id' => $area->id,
            'code' => 'KD'.$index.Str::upper(Str::random(2)),
            'name' => 'Meja KDS '.$index,
            'is_active' => true,
        ]);
    })->values();

    $this->openBills = app(OpenBillService::class);
    $this->settleService = app(OpenBillSettleService::class);

    $this->openBill = function (int $tableIndex = 1, string $guest = 'Tamu KDS'): OpenBill {
        return $this->openBills->open(
            $this->cashierShift->fresh(),
            [
                'channel_id' => $this->channel->id,
                'dining_table_id' => $this->tables[$tableIndex - 1]->id,
                'guest_label' => $guest,
            ],
            $this->cashier,
        )->fresh();
    };

    $this->addItem = function (OpenBill $bill, ?ProductVariant $variant = null, int $quantity = 1): OpenBillItem {
        $variant ??= $this->variant;

        return $this->openBills->addItem(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            [
                'expected_version' => $bill->fresh()->version,
                'variant_id' => $variant->id,
                'quantity' => $quantity,
                'selected_option_ids' => [],
            ],
            $this->cashier,
        );
    };

    $this->fireBill = function (OpenBill $bill): array {
        return $this->openBills->fire(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            (string) Str::uuid(),
            $this->cashier,
        );
    };

    $this->makeVariant = function (string $name, int $categoryId): ProductVariant {
        $product = Product::factory()->create([
            'category_id' => $categoryId,
            'name' => $name,
            'stock_mode' => 'recipe',
            'is_taxable' => true,
            'is_service_chargeable' => true,
        ]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'name' => 'Reguler',
            'default_price' => '10000.00',
        ]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'price' => '25000.00',
            'is_available' => true,
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '25000.00',
        ]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->unit->id,
            'net_qty' => '10.0000',
        ]);

        return $variant;
    };
});

/**
 * @param  list<string>  $needles
 * @return list<string>
 */
function kdsForbiddenKeys(mixed $payload, array $needles, string $path = ''): array
{
    if (! is_array($payload)) {
        return [];
    }

    $found = [];
    foreach ($payload as $key => $value) {
        $keyPath = $path === '' ? (string) $key : $path.'.'.$key;
        if (is_string($key)) {
            foreach ($needles as $needle) {
                if (str_contains(strtolower($key), $needle)) {
                    $found[] = $keyPath;
                    break;
                }
            }
        }
        $found = [...$found, ...kdsForbiddenKeys($value, $needles, $keyPath)];
    }

    return array_values(array_unique($found));
}

describe('backoffice KDS configuration', function () {

    it('validates and manages stations, routes, RBAC and inactive outlets', function () {
        $printer = ($this->makePrinter)();
        $inactivePrinter = ($this->makePrinter)(['is_active' => false]);

        $otherOutlet = Outlet::factory()->create(['is_active' => true]);
        $otherPrinter = ($this->makePrinter)(['outlet_id' => $otherOutlet->id]);
        $otherStation = KdsStation::query()->create([
            'outlet_id' => $otherOutlet->id,
            'code' => 'other-kitchen',
            'name' => 'Dapur Outlet Lain',
            'role' => 'kitchen',
            'warning_minutes' => 10,
            'overdue_minutes' => 15,
            'recall_window_minutes' => 120,
            'sound_enabled' => true,
            'is_default_for_role' => true,
            'is_active' => true,
            'version' => 1,
        ]);

        ($this->bo)('get', '/api/v1/backoffice/kds/stations', [], [], $this->manager)->assertOk();

        $kitchen = ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'kitchen-main',
            'name' => 'Dapur Utama',
            'role' => 'kitchen',
            'linked_printer_id' => $printer->id,
            'is_default_for_role' => true,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'kitchen-main')
            ->assertJsonPath('data.warning_minutes', 10)
            ->assertJsonPath('data.overdue_minutes', 15)
            ->assertJsonPath('data.recall_window_minutes', 120)
            ->assertJsonPath('data.linked_printer.id', $printer->id)
            ->assertJsonPath('data.version', 1);

        $kitchenId = (int) $kitchen->json('data.id');

        $bar = ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'bar',
            'name' => 'Bar',
            'role' => 'bar',
            'is_default_for_role' => true,
        ])->assertCreated()
            ->assertJsonPath('data.warning_minutes', 3)
            ->assertJsonPath('data.overdue_minutes', 5);
        $barId = (int) $bar->json('data.id');

        // Unique active linked printer per outlet.
        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'kitchen-second',
            'name' => 'Dapur Dua',
            'role' => 'kitchen',
            'linked_printer_id' => $printer->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['linked_printer_id']);

        // Printer must be active and belong to the same outlet; checker cannot link.
        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'kitchen-inactive',
            'name' => 'Dapur Nonaktif',
            'role' => 'kitchen',
            'linked_printer_id' => $inactivePrinter->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['linked_printer_id']);

        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'kitchen-other',
            'name' => 'Dapur Lain',
            'role' => 'kitchen',
            'linked_printer_id' => $otherPrinter->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['linked_printer_id']);

        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'expo',
            'name' => 'Expo',
            'role' => 'checker',
            'linked_printer_id' => $printer->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['linked_printer_id']);

        $checker = ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'expo',
            'name' => 'Expo',
            'role' => 'checker',
        ], [], $this->manager)->assertCreated();
        $checkerId = (int) $checker->json('data.id');

        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'kitchen-main',
            'name' => 'Duplikat',
            'role' => 'kitchen',
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);

        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'bad-sla',
            'name' => 'SLA Salah',
            'role' => 'kitchen',
            'warning_minutes' => 10,
            'overdue_minutes' => 10,
        ])->assertUnprocessable()->assertJsonValidationErrors(['overdue_minutes']);

        $updatedKitchen = ($this->bo)('put', "/api/v1/backoffice/kds/stations/{$kitchenId}", [
            'expected_version' => 1,
            'name' => 'Dapur Utama v2',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Dapur Utama v2')
            ->assertJsonPath('data.version', 2);

        ($this->bo)('put', "/api/v1/backoffice/kds/stations/{$kitchenId}", [
            'expected_version' => 1,
            'name' => 'Stale',
        ])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        $category = ProductCategory::factory()->create();

        ($this->bo)('put', '/api/v1/backoffice/kds/routes', [
            'routes' => [
                [
                    'scope_type' => 'category',
                    'category_id' => $category->id,
                    'station_id' => $kitchenId,
                ],
                [
                    'scope_type' => 'product',
                    'product_id' => $this->product->id,
                    'station_id' => $barId,
                ],
            ],
        ])->assertOk()
            ->assertJsonCount(2, 'data');

        ($this->bo)('get', '/api/v1/backoffice/kds/routes', [], [], $this->manager)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        ($this->bo)('put', '/api/v1/backoffice/kds/routes', [
            'routes' => [[
                'scope_type' => 'category',
                'category_id' => $category->id,
                'station_id' => $checkerId,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['routes.0.station_id']);

        ($this->bo)('put', '/api/v1/backoffice/kds/routes', [
            'routes' => [[
                'scope_type' => 'category',
                'category_id' => $category->id,
                'station_id' => $otherStation->id,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['routes.0.station_id']);

        ($this->bo)('delete', "/api/v1/backoffice/kds/stations/{$kitchenId}", [
            'expected_version' => 2,
        ])->assertStatus(409)->assertJsonPath('code', 'kds_station_in_use');

        ($this->bo)('delete', "/api/v1/backoffice/kds/stations/{$kitchenId}", [
            'expected_version' => 2,
            'detach_routes' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false);

        expect(KdsStationRoute::query()->where('station_id', $kitchenId)->count())->toBe(0);

        foreach ([$this->inventory, $this->cashier, $this->kitchen] as $actor) {
            ($this->bo)('get', '/api/v1/backoffice/kds/stations', [], [], $actor)->assertForbidden();
            ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
                'code' => 'nope',
                'name' => 'Nope',
                'role' => 'kitchen',
            ], [], $actor)->assertForbidden();
        }

        // Admin GET audit remains allowed on an inactive outlet; mutations are blocked.
        $inactiveOutlet = Outlet::factory()->create(['is_active' => false]);
        ($this->bo)('get', '/api/v1/backoffice/kds/stations', [], ['X-Outlet-Id' => (string) $inactiveOutlet->id])
            ->assertOk();

        ($this->bo)('post', '/api/v1/backoffice/kds/stations', [
            'code' => 'inactive-station',
            'name' => 'Tidak Boleh',
            'role' => 'kitchen',
        ], ['X-Outlet-Id' => (string) $inactiveOutlet->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');
    });
});

describe('POS KDS display and RBAC', function () {

    it('serves zero-money tickets to kitchen without a shift, allows read-only cashier and blocks other roles', function () {
        $station = ($this->makeStation)([
            'code' => 'kitchen',
            'name' => 'Dapur',
            'is_default_for_role' => true,
        ]);

        $order = $this->checkoutOrder([], $this->cashier);
        $ticket = KdsTicket::query()->where('order_id', $order->id)->firstOrFail();

        expect((int) $ticket->station_id)->toBe($station->id)
            ->and($ticket->source_type)->toBe(KdsTicket::SOURCE_DIRECT_ORDER)
            ->and($ticket->idempotency_key)->toBe("order:{$order->id}:st:{$station->id}")
            ->and($ticket->source_group_key)->toBe("order:{$order->id}")
            ->and($ticket->status)->toBe(KdsTicket::STATUS_NEW)
            ->and($ticket->items()->count())->toBe(1)
            ->and($ticket->items()->first()->quantity)->toBe(1);

        $headers = ['X-Outlet-Id' => (string) $this->outlet->id];

        $stationsResponse = ($this->pos)('get', '/api/v1/pos/kds/stations', [], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $station->id);
        $ticketsResponse = ($this->pos)('get', '/api/v1/pos/kds/tickets', [], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.full_sync', true)
            ->assertJsonPath('data.tickets.0.id', $ticket->id)
            ->assertJsonPath('data.all_day_counts.0.active_qty', 1);
        $expoResponse = ($this->pos)('get', '/api/v1/pos/kds/expo', [], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.groups.0.source_group_key', "order:{$order->id}")
            ->assertJsonPath('data.groups.0.stations.0.station_id', $station->id);

        $forbiddenKeys = ['price', 'subtotal', 'tax', 'discount', 'total', 'payment', 'cost', 'hpp', 'wac'];
        expect(kdsForbiddenKeys($stationsResponse->json('data'), $forbiddenKeys))->toBe([])
            ->and(kdsForbiddenKeys($ticketsResponse->json('data'), $forbiddenKeys))->toBe([])
            ->and(kdsForbiddenKeys($expoResponse->json('data'), $forbiddenKeys))->toBe([]);

        // Kitchen (no cashier shift) can mutate ticket state.
        $item = $ticket->items()->firstOrFail();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/items/{$item->id}/status", [
            'status' => 'in_progress',
            'expected_version' => 1,
        ], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        $fresh = $ticket->fresh();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'ready_all',
            'expected_version' => (int) $fresh->version,
        ], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        $fresh = $ticket->fresh();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'bump',
            'expected_version' => (int) $fresh->version,
        ], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.status', 'bumped');

        // Incremental polling reports removed active tickets and history.
        $since = $ticketsResponse->json('data.server_time');
        $afterBump = ($this->pos)('get', '/api/v1/pos/kds/tickets?scope=active&updated_after='.urlencode($since), [], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.full_sync', false);
        expect($afterBump->json('data.removed_ticket_ids'))->toContain($ticket->id);

        ($this->pos)('get', '/api/v1/pos/kds/tickets?scope=history', [], $headers, $this->kitchen)
            ->assertOk()
            ->assertJsonPath('data.tickets.0.status', 'bumped');

        // Cashier read-only; inventory and transaction routes denied for kitchen.
        ($this->pos)('get', '/api/v1/pos/kds/tickets', [], $headers, $this->cashier)->assertOk();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'recall',
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->cashier)->assertForbidden();

        ($this->pos)('get', '/api/v1/pos/kds/tickets', [], $headers, $this->inventory)->assertForbidden();
        ($this->pos)('get', '/api/v1/pos/orders', [], [], $this->kitchen)->assertForbidden();
        ($this->bo)('get', '/api/v1/backoffice/kds/stations', [], [], $this->kitchen)->assertForbidden();
    });

    it('does not create direct-order tickets for Open Bill settlements or equal-split shares, and keeps split immutable', function () {
        ($this->makeStation)(['code' => 'kitchen', 'name' => 'Dapur', 'is_default_for_role' => true]);

        $bill = ($this->openBill)(1);
        ($this->addItem)($bill, $this->variant, 2);
        ($this->fireBill)($bill);

        $ticket = KdsTicket::query()->firstOrFail();
        $beforeItems = $ticket->items()->pluck('quantity')->all();

        $fresh = $bill->fresh();
        $grand = $this->openBills->quote($fresh, $this->outlet->id)->grandTotal;
        $order = $this->settleService->settle(
            $this->cashierShift->fresh(),
            $fresh,
            $fresh->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '50000.00', 2)]],
            (string) Str::uuid(),
            $this->cashier,
        );

        expect(KdsTicket::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(KdsTicket::query()->count())->toBe(1)
            ->and($ticket->fresh()->items()->pluck('quantity')->all())->toBe($beforeItems);

        // Equal split on another fired bill does not mutate KDS tickets.
        $bill2 = ($this->openBill)(2);
        ($this->addItem)($bill2, $this->variant, 2);
        ($this->fireBill)($bill2);
        $ticket2 = KdsTicket::query()->where('open_bill_id', $bill2->id)->firstOrFail();
        $this->openBills->equalSplit(
            $this->cashierShift->fresh(),
            $bill2->fresh(),
            ['expected_version' => $bill2->fresh()->version, 'parts' => 2],
            (string) Str::uuid(),
            $this->cashier,
        );

        expect(KdsTicket::query()->where('open_bill_id', $bill2->id)->count())->toBe(1)
            ->and($ticket2->fresh()->items()->count())->toBe(1)
            ->and($ticket2->fresh()->items()->first()->quantity)->toBe(2);

        $share = OpenBill::query()->where('equal_split_parent_bill_id', $bill2->id)->orderBy('equal_split_index')->firstOrFail();
        $shareTotal = (string) $share->equal_split_allocated_grand_total;
        $shareOrder = $this->settleService->settle(
            $this->cashierShift->fresh(),
            $share->fresh(),
            $share->fresh()->version,
            $shareTotal,
            'none',
            [['payment_method' => 'cash', 'amount' => $shareTotal, 'cash_received' => bcadd($shareTotal, '50000.00', 2)]],
            (string) Str::uuid(),
            $this->cashier,
        );

        expect(KdsTicket::query()->where('order_id', $shareOrder->id)->count())->toBe(0)
            ->and(KdsTicket::query()->where('open_bill_id', $bill2->id)->count())->toBe(1);
    });
});

describe('KDS routing, lifecycle and hooks', function () {

    it('routes product override before category override, inherits linked printer routes, falls back to default kitchen and skips without stations', function () {
        $barPrinter = ($this->makePrinter)();
        $kitchenStation = ($this->makeStation)([
            'code' => 'kitchen',
            'name' => 'Dapur',
            'role' => KdsStation::ROLE_KITCHEN,
            'is_default_for_role' => true,
        ]);
        $barStation = ($this->makeStation)([
            'code' => 'bar',
            'name' => 'Bar',
            'role' => KdsStation::ROLE_BAR,
            'linked_printer_id' => $barPrinter->id,
        ]);

        KdsStationRoute::query()->create([
            'outlet_id' => $this->outlet->id,
            'scope_type' => 'category',
            'category_id' => $this->product->category_id,
            'station_id' => $kitchenStation->id,
        ]);
        KdsStationRoute::query()->create([
            'outlet_id' => $this->outlet->id,
            'scope_type' => 'product',
            'product_id' => $this->product->id,
            'station_id' => $barStation->id,
        ]);

        $bill1 = ($this->openBill)(1);
        ($this->addItem)($bill1, $this->variant, 1);
        ($this->fireBill)($bill1);

        expect(KdsTicket::query()->where('open_bill_id', $bill1->id)->pluck('station_id')->all())
            ->toBe([$barStation->id]);

        // Round 2 only includes newly fired items and does not duplicate round 1.
        $firstTicket = KdsTicket::query()->where('open_bill_id', $bill1->id)->firstOrFail();
        $bill1 = $bill1->fresh();
        ($this->addItem)($bill1, $this->variant, 1);
        ($this->fireBill)($bill1);
        $round2 = KdsTicket::query()
            ->where('open_bill_id', $bill1->id)
            ->where('round_no', 2)
            ->firstOrFail();

        expect($round2->items()->count())->toBe(1)
            ->and($firstTicket->fresh()->round_no)->toBe(1)
            ->and($firstTicket->fresh()->items()->count())->toBe(1);

        // Category override wins once the product override is gone.
        KdsStationRoute::query()->where('scope_type', 'product')->delete();
        $bill2 = ($this->openBill)(2);
        ($this->addItem)($bill2, $this->variant, 1);
        ($this->fireBill)($bill2);

        expect(KdsTicket::query()->where('open_bill_id', $bill2->id)->pluck('station_id')->all())
            ->toBe([$kitchenStation->id]);

        // Printer inheritance via linked_printer_id -> print_station_routes.
        KdsStationRoute::query()->delete();
        PrintStationRoute::query()->create([
            'outlet_id' => $this->outlet->id,
            'station_key' => 'bar-print',
            'name' => 'Bar Print',
            'document_type' => PrintStationRoute::DOCUMENT_KOT,
            'product_category_id' => $this->product->category_id,
            'printer_id' => $barPrinter->id,
            'is_active' => true,
            'version' => 1,
        ]);
        $bill3 = ($this->openBill)(3);
        ($this->addItem)($bill3, $this->variant, 1);
        ($this->fireBill)($bill3);

        expect(KdsTicket::query()->where('open_bill_id', $bill3->id)->pluck('station_id')->all())
            ->toBe([$barStation->id]);

        // Default kitchen when no explicit or linked-printer route matches.
        PrintStationRoute::query()->delete();
        $bill4 = ($this->openBill)(4);
        ($this->addItem)($bill4, $this->variant, 1);
        ($this->fireBill)($bill4);

        expect(KdsTicket::query()->where('open_bill_id', $bill4->id)->pluck('station_id')->all())
            ->toBe([$kitchenStation->id]);

        // Paperless outlet with zero active stations is a safe no-op.
        KdsStation::query()->update(['is_active' => false]);
        $before = KdsTicket::query()->count();
        $bill5 = ($this->openBill)(5);
        ($this->addItem)($bill5, $this->variant, 1);
        ($this->fireBill)($bill5);

        expect(KdsTicket::query()->count())->toBe($before);
    });

    it('tracks partial-qty split void lineage, blocks bump until ack, and allows bump after remaining portions are ready', function () {
        ($this->makeStation)(['code' => 'kitchen', 'name' => 'Dapur', 'is_default_for_role' => true]);
        $headers = ['X-Outlet-Id' => (string) $this->outlet->id];

        $bill = ($this->openBill)(1);
        ($this->addItem)($bill, $this->variant, 3);
        ($this->fireBill)($bill);

        $ticket = KdsTicket::query()->where('open_bill_id', $bill->id)->firstOrFail();
        $kdsItem = $ticket->items()->firstOrFail();
        $originalItem = OpenBillItem::query()->where('open_bill_id', $bill->id)->where('status', OpenBillItem::STATUS_FIRED)->firstOrFail();

        $split = $this->openBills->split(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            ['expected_version' => $bill->fresh()->version, 'items' => [['open_bill_item_id' => $originalItem->id, 'qty' => 1]]],
            (string) Str::uuid(),
            $this->cashier,
        );
        $source = $split['source_bill']->fresh();
        $child = $split['child_bill']->fresh();
        $childItem = OpenBillItem::query()->where('open_bill_id', $child->id)->where('status', OpenBillItem::STATUS_FIRED)->firstOrFail();

        $this->openBills->voidItem(
            $this->cashierShift->fresh(),
            $child->fresh(),
            $childItem,
            $child->fresh()->version,
            'Tamu batalkan 1 porsi',
            (string) Str::uuid(),
            $this->manager,
        );

        $kdsItem->refresh();
        expect(KdsTicket::query()->count())->toBe(1)
            ->and($kdsItem->quantity)->toBe(3)
            ->and($kdsItem->voided_qty)->toBe(1)
            ->and($kdsItem->acked_void_qty)->toBe(0)
            ->and($kdsItem->activeQty())->toBe(2)
            ->and($kdsItem->last_void_reason)->toBe('Tamu batalkan 1 porsi')
            ->and(KdsTicketItemVoid::query()->where('source_key', "open_bill_item:{$childItem->id}")->exists())->toBeTrue();

        $counts = ($this->pos)('get', '/api/v1/pos/kds/tickets', [], $headers, $this->kitchen)->assertOk();
        expect($counts->json('data.all_day_counts.0.active_qty'))->toBe(2);

        // Bump is blocked while a void awaits acknowledgment.
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'bump',
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertStatus(409)->assertJsonPath('code', 'void_ack_required');

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/items/{$kdsItem->id}/ack-void", [
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.items.0.acked_void_qty', 1);

        // Second-level split of the remaining 2 -> 1 + 1, then void one portion.
        $sourceItem = OpenBillItem::query()->where('open_bill_id', $source->id)->where('status', OpenBillItem::STATUS_FIRED)->firstOrFail();
        $split2 = $this->openBills->split(
            $this->cashierShift->fresh(),
            $source->fresh(),
            ['expected_version' => $source->fresh()->version, 'items' => [['open_bill_item_id' => $sourceItem->id, 'qty' => 1]]],
            (string) Str::uuid(),
            $this->cashier,
        );
        $secondChild = $split2['child_bill']->fresh();
        $secondChildItem = OpenBillItem::query()->where('open_bill_id', $secondChild->id)->where('status', OpenBillItem::STATUS_FIRED)->firstOrFail();
        $this->openBills->voidItem(
            $this->cashierShift->fresh(),
            $secondChild->fresh(),
            $secondChildItem,
            $secondChild->fresh()->version,
            'Tamu batalkan porsi kedua',
            (string) Str::uuid(),
            $this->manager,
        );

        $kdsItem->refresh();
        expect($kdsItem->voided_qty)->toBe(2)
            ->and($kdsItem->acked_void_qty)->toBe(1)
            ->and($kdsItem->activeQty())->toBe(1);

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/items/{$kdsItem->id}/ack-void", [
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.items.0.acked_void_qty', 2);

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/items/{$kdsItem->id}/status", [
            'status' => 'ready',
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', 'ready');

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'bump',
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', 'bumped');
    });

    it('handles all-voided tickets, move table labels, cancel hooks, recall and immutable events', function () {
        $station = ($this->makeStation)([
            'code' => 'kitchen',
            'name' => 'Dapur',
            'is_default_for_role' => true,
            'recall_window_minutes' => 30,
        ]);
        $headers = ['X-Outlet-Id' => (string) $this->outlet->id];

        $bill = ($this->openBill)(1);
        ($this->addItem)($bill, $this->variant, 1);
        ($this->fireBill)($bill);
        $ticket = KdsTicket::query()->where('open_bill_id', $bill->id)->firstOrFail();
        $kdsItem = $ticket->items()->firstOrFail();

        // Move table updates active ticket label and records event.
        $target = $this->tables[1];
        $this->openBills->moveTable(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            (int) $target->id,
            (int) $bill->fresh()->version,
            (string) Str::uuid(),
            $this->cashier,
        );
        expect($ticket->fresh()->table_label)->toBe($target->name)
            ->and(KdsTicketEvent::query()->where('kds_ticket_id', $ticket->id)->where('event_type', 'table_updated')->count())->toBe(1);

        // Void the only item: ticket stays on the active board until ack.
        $line = OpenBillItem::query()->where('open_bill_id', $bill->id)->firstOrFail();
        $this->openBills->voidItem(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $line,
            (int) $bill->fresh()->version,
            'Tamu batalkan semua',
            (string) Str::uuid(),
            $this->manager,
        );

        expect($kdsItem->fresh()->voided_qty)->toBe(1)
            ->and($kdsItem->fresh()->status)->toBe(KdsTicketItem::STATUS_CANCELLED)
            ->and($ticket->fresh()->status)->toBe(KdsTicket::STATUS_NEW);

        $active = ($this->pos)('get', '/api/v1/pos/kds/tickets?scope=active', [], $headers, $this->kitchen)->assertOk();
        expect(collect($active->json('data.tickets'))->pluck('id')->all())->toContain($ticket->id);

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/status", [
            'action' => 'bump',
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertStatus(409)->assertJsonPath('code', 'void_ack_required');

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket->id}/items/{$kdsItem->id}/ack-void", [
            'expected_version' => (int) $ticket->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        expect($ticket->fresh()->status)->toBe(KdsTicket::STATUS_CANCELLED)
            ->and($ticket->fresh()->cancelled_at)->not->toBeNull();

        // Event trigger blocks UPDATE/DELETE (roll back to a savepoint so the
        // PostgreSQL test transaction stays usable afterwards).
        $event = KdsTicketEvent::query()->where('kds_ticket_id', $ticket->id)->firstOrFail();
        DB::statement('SAVEPOINT kds_event_trigger_test');
        $mutationRejected = false;
        try {
            DB::table('kds_ticket_events')->where('id', $event->id)->update(['event_type' => 'tampered']);
        } catch (QueryException) {
            $mutationRejected = true;
        }
        DB::statement('ROLLBACK TO SAVEPOINT kds_event_trigger_test');
        expect($mutationRejected)->toBeTrue();

        // Recall a bumped ticket, then expire the recall window.
        $bill2 = ($this->openBill)(3);
        ($this->addItem)($bill2, $this->variant, 1);
        ($this->fireBill)($bill2);
        $ticket2 = KdsTicket::query()->where('open_bill_id', $bill2->id)->firstOrFail();
        $item2 = $ticket2->items()->firstOrFail();

        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket2->id}/status", [
            'action' => 'ready_all',
            'expected_version' => (int) $ticket2->fresh()->version,
        ], $headers, $this->kitchen)->assertOk();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket2->id}/status", [
            'action' => 'bump',
            'expected_version' => (int) $ticket2->fresh()->version,
        ], $headers, $this->kitchen)->assertOk();

        $recalled = ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket2->id}/status", [
            'action' => 'recall',
            'expected_version' => (int) $ticket2->fresh()->version,
        ], $headers, $this->kitchen)->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.recalled_count', 1);
        expect($recalled->json('data.id'))->toBe($ticket2->id);

        // Expire recall window.
        $ticket2->update([
            'status' => KdsTicket::STATUS_BUMPED,
            'bumped_at' => now()->subMinutes(31),
            'ready_at' => now(),
        ]);
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket2->id}/status", [
            'action' => 'recall',
            'expected_version' => (int) $ticket2->fresh()->version,
        ], $headers, $this->kitchen)->assertStatus(409)->assertJsonPath('code', 'kds_recall_window_expired');

        // Moving a table never touches an already bumped ticket.
        $beforeVersion = (int) $ticket2->fresh()->version;
        $beforeLabel = $ticket2->fresh()->table_label;
        $this->openBills->moveTable(
            $this->cashierShift->fresh(),
            $bill2->fresh(),
            (int) $this->tables[3]->id,
            (int) $bill2->fresh()->version,
            (string) Str::uuid(),
            $this->cashier,
        );
        expect($ticket2->fresh()->table_label)->toBe($beforeLabel)
            ->and($ticket2->fresh()->version)->toBe($beforeVersion);

        // Force-cancel bill marks active ticket items as void pending ack.
        $bill3 = ($this->openBill)(5);
        ($this->addItem)($bill3, $this->variant, 1);
        ($this->fireBill)($bill3);
        $ticket3 = KdsTicket::query()->where('open_bill_id', $bill3->id)->firstOrFail();
        $this->openBills->forceCancel(
            $bill3->fresh(),
            (int) $bill3->fresh()->version,
            'Pembatalan paksa meja',
            (string) Str::uuid(),
            $this->admin,
        );
        expect($ticket3->items()->first()->voided_qty)->toBe(1)
            ->and($ticket3->items()->first()->status)->toBe(KdsTicketItem::STATUS_CANCELLED)
            ->and($ticket3->fresh()->status)->toBe(KdsTicket::STATUS_NEW);

        // Expo group bump requires ready items and matching versions, then bumps all stations.
        $bill4 = ($this->openBill)(6);
        ($this->addItem)($bill4, $this->variant, 1);
        ($this->fireBill)($bill4);
        $ticket4 = KdsTicket::query()->where('open_bill_id', $bill4->id)->firstOrFail();
        ($this->pos)('post', "/api/v1/pos/kds/tickets/{$ticket4->id}/status", [
            'action' => 'ready_all',
            'expected_version' => (int) $ticket4->fresh()->version,
        ], $headers, $this->kitchen)->assertOk();
        $readyTicket = $ticket4->fresh();
        $bumpedGroup = ($this->pos)('post', '/api/v1/pos/kds/expo/bump-group', [
            'source_group_key' => $readyTicket->source_group_key,
            'expected_versions' => [(string) $readyTicket->id => (int) $readyTicket->version],
        ], $headers, $this->kitchen)->assertOk();
        expect($bumpedGroup->json('data.0.status'))->toBe('bumped');
    });
});
