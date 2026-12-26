<?php

use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use App\Models\OutletPrinter;
use App\Models\OutletReconciliationSetting;
use App\Models\PrintJob;
use App\Models\PrintJobEvent;
use App\Models\PrintStationRoute;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Printing\EscPosEncoder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    $this->manager->update(['pin_code' => Hash::make('123456')]);
    $this->admin->update(['pin_code' => Hash::make('123456')]);

    $this->makePrinter = fn (array $overrides = []): OutletPrinter => OutletPrinter::query()->create(array_merge([
        'outlet_id' => $this->outlet->id,
        'name' => 'Kasir '.Str::random(4),
        'connection_type' => OutletPrinter::CONNECTION_NETWORK,
        'host' => '192.168.1.50',
        'port' => 9100,
        'usb_path' => null,
        'chars_per_line' => 32,
        'supports_cash_drawer' => true,
        'is_active' => true,
        'version' => 1,
    ], $overrides));

    $this->makeRoute = fn (OutletPrinter $printer, array $overrides = []): PrintStationRoute => PrintStationRoute::query()->create(array_merge([
        'outlet_id' => $this->outlet->id,
        'station_key' => 'cashier',
        'name' => 'Kasir',
        'document_type' => PrintStationRoute::DOCUMENT_RECEIPT,
        'product_category_id' => null,
        'printer_id' => $printer->id,
        'is_active' => true,
        'version' => 1,
    ], $overrides));

    $this->flush = function (): void {
        $this->flushHeaders();
    };

    $this->pos = function (string $method, string $url, array $payload = [], array $headers = [], ?User $actor = null) {
        ($this->flush)();
        Sanctum::actingAs($actor ?? $this->cashier);

        return $this->withHeaders($headers)->{$method.'Json'}($url, $payload);
    };

    $this->bo = function (string $method, string $url, array $payload = [], array $headers = [], ?User $actor = null) {
        ($this->flush)();
        Sanctum::actingAs($actor ?? $this->admin);

        return $this->withHeaders($headers)->{$method.'Json'}($url, $payload);
    };

    $this->printJob = function (array $payload, ?string $key = null, ?User $actor = null) {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

        return ($this->pos)('post', '/api/v1/pos/print-jobs', $payload, $headers, $actor);
    };

    $this->checkout = function (array $overrides = []): Order {
        ($this->flush)();
        Sanctum::actingAs($this->cashier);

        $response = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/pos/orders', $this->checkoutPayload($overrides))
            ->assertCreated();

        return Order::query()->findOrFail((int) $response->json('data.id'));
    };
});

describe('backoffice printer and route configuration', function () {

    it('supports admin CRUD, manager read-only and rejects other roles', function () {
        $printer = ($this->bo)('post', '/api/v1/backoffice/printers', [
            'name' => 'Kasir Utama',
            'connection_type' => 'network',
            'host' => '192.168.1.50',
            'port' => 9100,
            'chars_per_line' => 32,
            'supports_cash_drawer' => true,
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Kasir Utama')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by', $this->admin->id);

        $printerId = (int) $printer->json('data.id');

        ($this->bo)('get', '/api/v1/backoffice/printers', [], [], $this->manager)
            ->assertOk()
            ->assertJsonCount(1, 'data');

        ($this->bo)('post', '/api/v1/backoffice/printers', [
            'name' => 'Nope',
            'connection_type' => 'usb',
            'usb_path' => '/dev/usb/lp0',
            'chars_per_line' => 58,
        ], [], $this->manager)->assertForbidden();

        ($this->bo)('get', '/api/v1/backoffice/printers', [], [], $this->inventory)->assertForbidden();
        ($this->bo)('get', '/api/v1/backoffice/printers', [], [], $this->cashier)->assertForbidden();

        ($this->bo)('put', "/api/v1/backoffice/printers/{$printerId}", [
            'expected_version' => 1,
            'name' => 'Kasir USB',
            'connection_type' => 'usb',
            'usb_path' => '/dev/usb/lp0',
            'chars_per_line' => 42,
        ])->assertOk()
            ->assertJsonPath('data.connection_type', 'usb')
            ->assertJsonPath('data.host', null)
            ->assertJsonPath('data.port', null)
            ->assertJsonPath('data.usb_path', '/dev/usb/lp0')
            ->assertJsonPath('data.chars_per_line', 42)
            ->assertJsonPath('data.version', 2);

        ($this->bo)('put', "/api/v1/backoffice/printers/{$printerId}", [
            'expected_version' => 1,
            'name' => 'Stale',
            'connection_type' => 'usb',
            'usb_path' => '/dev/usb/lp1',
        ])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        ($this->bo)('post', '/api/v1/backoffice/printers', [
            'name' => 'Kasir USB',
            'connection_type' => 'usb',
            'usb_path' => '/dev/usb/lp2',
            'chars_per_line' => 32,
        ])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        $routeResponse = ($this->bo)('post', '/api/v1/backoffice/print-station-routes', [
            'station_key' => 'cashier',
            'name' => 'Kasir',
            'document_type' => 'receipt',
            'product_category_id' => null,
            'printer_id' => $printerId,
            'is_active' => true,
        ])->assertCreated();

        $routeId = (int) $routeResponse->json('data.id');

        ($this->bo)('post', '/api/v1/backoffice/print-station-routes', [
            'station_key' => 'cashier',
            'name' => 'Kasir lagi',
            'document_type' => 'receipt',
            'printer_id' => $printerId,
        ])->assertUnprocessable()->assertJsonValidationErrors(['station_key']);

        $category = ProductCategory::factory()->create();
        ($this->bo)('post', '/api/v1/backoffice/print-station-routes', [
            'station_key' => 'kitchen',
            'name' => 'Dapur',
            'document_type' => 'receipt',
            'product_category_id' => $category->id,
            'printer_id' => $printerId,
        ])->assertUnprocessable()->assertJsonValidationErrors(['product_category_id']);

        ($this->bo)('delete', "/api/v1/backoffice/printers/{$printerId}", ['expected_version' => 2])
            ->assertStatus(409)->assertJsonPath('code', 'printer_in_use');

        ($this->bo)('delete', "/api/v1/backoffice/print-station-routes/{$routeId}", ['expected_version' => 1])
            ->assertOk();

        ($this->bo)('delete', "/api/v1/backoffice/printers/{$printerId}", ['expected_version' => 2])
            ->assertOk();

        expect(OutletPrinter::query()->count())->toBe(0);
    });

    it('scopes printers by X-Outlet-Id and guards inactive outlets', function () {
        $printer = ($this->makePrinter)();

        $secondOutlet = Outlet::factory()->create(['is_active' => true]);
        $otherPrinter = ($this->makePrinter)(['outlet_id' => $secondOutlet->id, 'name' => 'Outlet Dua']);

        ($this->bo)('get', '/api/v1/backoffice/printers', [], ['X-Outlet-Id' => (string) $secondOutlet->id])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $otherPrinter->id);

        ($this->bo)('get', '/api/v1/backoffice/printers')
            ->assertOk()
            ->assertJsonPath('data.0.id', $printer->id);

        $secondOutlet->update(['is_active' => false]);

        ($this->bo)('get', '/api/v1/backoffice/printers', [], ['X-Outlet-Id' => (string) $secondOutlet->id])
            ->assertOk()
            ->assertJsonPath('data.0.id', $otherPrinter->id);

        ($this->bo)('post', '/api/v1/backoffice/printers', [
            'name' => 'Tidak Boleh',
            'connection_type' => 'network',
            'host' => '10.0.0.5',
            'port' => 9100,
            'chars_per_line' => 32,
        ], ['X-Outlet-Id' => (string) $secondOutlet->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');
    });

    it('creates a test print job and lets only admin reprint or open drawer from BO', function () {
        $printer = ($this->makePrinter)();

        ($this->bo)('post', "/api/v1/backoffice/printers/{$printer->id}/test-print", [], [], $this->manager)
            ->assertForbidden();

        $testPrint = ($this->bo)('post', "/api/v1/backoffice/printers/{$printer->id}/test-print")
            ->assertCreated()
            ->assertJsonPath('data.document_type', 'test_print')
            ->assertJsonPath('data.station_key', 'test')
            ->assertJsonPath('data.preview.type', 'test_print');

        $jobId = (int) $testPrint->json('data.id');
        $bytes = base64_decode((string) $testPrint->json('data.content_base64'), true);
        expect($bytes)->toStartWith(EscPosEncoder::CMD_INIT)->toContain('TES CETAK PRINTER');

        ($this->bo)('get', '/api/v1/backoffice/print-jobs', [], [], $this->manager)
            ->assertOk()
            ->assertJsonPath('data.0.id', $jobId)
            ->assertJsonMissingPath('data.0.content_base64');

        ($this->bo)('get', "/api/v1/backoffice/print-jobs/{$jobId}", [], [], $this->manager)
            ->assertOk()
            ->assertJsonPath('data.events.0.event_type', 'test_printed');

        ($this->bo)('post', "/api/v1/backoffice/print-jobs/{$jobId}/reprint", [
            'reason' => 'Tes ulang dari BO',
        ], [], $this->manager)->assertForbidden();

        // The test_print document type is intentionally not reprintable.
        ($this->bo)('post', "/api/v1/backoffice/print-jobs/{$jobId}/reprint", [
            'reason' => 'Tes ulang dari BO',
        ])->assertUnprocessable();
    });
});

describe('pos print job creation', function () {

    it('creates a cash receipt with drawer pulse, equal split banner and idempotent replay', function () {
        $this->manager->update(['pin_code' => Hash::make('123456')]);

        $parent = OpenBill::factory()->create([
            'opened_by_shift_id' => $this->cashierShift->id,
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $this->channel->id,
            'opened_by_user_id' => $this->cashier->id,
            'status' => OpenBill::STATUS_SPLIT,
        ]);
        $order = Order::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
            'subtotal_amount' => '6250.00',
            'grand_total' => '6250.00',
            'net_proceeds' => '6250.00',
            'merchant_payout_estimate' => '6250.00',
            'equal_split_parent_bill_id' => $parent->id,
        ]);
        OrderPayment::factory()->create([
            'order_id' => $order->id,
            'payment_method' => 'cash',
            'amount' => '6250.00',
            'cash_received' => '10000.00',
            'change_amount' => '3750.00',
        ]);
        $share = OpenBill::factory()->create([
            'opened_by_shift_id' => $this->cashierShift->id,
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $this->channel->id,
            'opened_by_user_id' => $this->cashier->id,
            'status' => OpenBill::STATUS_SETTLED,
            'equal_split_parent_bill_id' => $parent->id,
            'equal_split_index' => 2,
            'equal_split_count' => 4,
            'equal_split_allocated_subtotal' => '6250.00',
            'equal_split_allocated_service_charge' => '0.00',
            'equal_split_allocated_item_tax' => '0.00',
            'equal_split_allocated_service_charge_tax' => '0.00',
            'equal_split_allocated_tax' => '0.00',
            'equal_split_allocated_rounding' => '0.00',
            'equal_split_allocated_grand_total' => '6250.00',
            'settled_order_id' => $order->id,
            'settled_by_user_id' => $this->cashier->id,
            'settled_at' => now(),
        ]);

        $printer = ($this->makePrinter)(['name' => 'Kasir']);
        ($this->makeRoute)($printer);

        $key = (string) Str::uuid();
        $response = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], $key)->assertCreated();

        expect($response->json('data'))->toHaveCount(1);
        $job = $response->json('data.0');
        expect($job['document_type'])->toBe('receipt')
            ->and($job['reference_type'])->toBe('order')
            ->and($job['reference_id'])->toBe($order->id)
            ->and($job['printer']['id'])->toBe($printer->id)
            ->and($job['printer']['host'])->toBe('192.168.1.50')
            ->and($job['preview']['type'])->toBe('receipt')
            ->and($job['preview']['subtitle'][0])->toBe('BAGIAN 2/4')
            ->and($job['preview']['open_drawer'])->toBeTrue()
            ->and($job['events'][0]['event_type'])->toBe('created');

        $bytes = base64_decode((string) $job['content_base64'], true);
        expect($bytes)->toStartWith(EscPosEncoder::CMD_INIT)
            ->and($bytes)->toContain('BAGIAN 2/4')
            ->and($bytes)->toContain('STRUK PEMBAYARAN')
            ->and($bytes)->toContain(EscPosEncoder::CMD_PULSE)
            ->and($bytes)->toEndWith(EscPosEncoder::CMD_CUT)
            ->and(hash('sha256', $bytes))->toBe($job['content_sha256'])
            ->and(strlen($bytes))->toBe($job['byte_length']);

        // Replaying the same idempotency key returns the same job.
        $replay = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], $key)->assertCreated();
        expect($replay->headers->get('Idempotent-Replay'))->toBe('true')
            ->and($replay->json('data.0.id'))->toBe($job['id'])
            ->and(PrintJob::query()->count())->toBe(1);

        // Reusing the key for a different document type conflicts.
        ($this->printJob)(['document_type' => 'proforma', 'open_bill_id' => $share->id], $key)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');

        // Missing or malformed Idempotency-Key is rejected.
        ($this->pos)('post', '/api/v1/pos/print-jobs', [
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        ($this->printJob)(['document_type' => 'receipt', 'order_id' => $order->id], 'not-a-uuid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    });

    it('splits kot jobs by category route, only prints fired items of the requested round and hides prices', function () {
        $kitchenPrinter = ($this->makePrinter)(['name' => 'Printer Dapur']);
        $barPrinter = ($this->makePrinter)(['name' => 'Printer Bar']);
        $receiptPrinter = ($this->makePrinter)(['name' => 'Printer Kasir']);

        ($this->makeRoute)($receiptPrinter);
        ($this->makeRoute)($kitchenPrinter, [
            'station_key' => 'kitchen',
            'name' => 'Dapur',
            'document_type' => 'kot',
        ]);
        $kitchenCategory = ProductCategory::factory()->create();
        $barCategory = ProductCategory::factory()->create();

        ($this->makeRoute)($barPrinter, [
            'station_key' => 'bar',
            'name' => 'Bar',
            'document_type' => 'kot',
            'product_category_id' => $barCategory->id,
        ]);

        $kitchenProduct = Product::factory()->create(['category_id' => $kitchenCategory->id]);
        $kitchenVariant = ProductVariant::factory()->create(['product_id' => $kitchenProduct->id]);
        $barProduct = Product::factory()->create(['category_id' => $barCategory->id]);
        $barVariant = ProductVariant::factory()->create(['product_id' => $barProduct->id]);

        $bill = OpenBill::factory()->create([
            'opened_by_shift_id' => $this->cashierShift->id,
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $this->channel->id,
            'opened_by_user_id' => $this->cashier->id,
            'current_round_no' => 2,
            'bill_number' => 'BILL-KOT-1',
        ]);

        OpenBillItem::factory()->create([
            'open_bill_id' => $bill->id,
            'origin_bill_id' => $bill->id,
            'product_variant_id' => $kitchenVariant->id,
            'product_id' => $kitchenProduct->id,
            'product_name_snapshot' => 'Nasi Goreng',
            'variant_name_snapshot' => 'Pedas',
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => 1,
            'fired_at' => now()->subMinutes(10),
        ]);
        OpenBillItem::factory()->create([
            'open_bill_id' => $bill->id,
            'origin_bill_id' => $bill->id,
            'product_variant_id' => $kitchenVariant->id,
            'product_id' => $kitchenProduct->id,
            'product_name_snapshot' => 'Nasi Goreng',
            'variant_name_snapshot' => 'Pedas',
            'quantity' => 2,
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => 2,
            'fired_at' => now(),
        ]);
        OpenBillItem::factory()->create([
            'open_bill_id' => $bill->id,
            'origin_bill_id' => $bill->id,
            'product_variant_id' => $barVariant->id,
            'product_id' => $barProduct->id,
            'product_name_snapshot' => 'Es Teh',
            'variant_name_snapshot' => 'Jumbo',
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => 2,
            'fired_at' => now(),
        ]);
        OpenBillItem::factory()->create([
            'open_bill_id' => $bill->id,
            'origin_bill_id' => $bill->id,
            'product_variant_id' => $barVariant->id,
            'product_id' => $barProduct->id,
            'product_name_snapshot' => 'Es Jeruk',
            'variant_name_snapshot' => 'Reguler',
            'status' => OpenBillItem::STATUS_DRAFT,
            'round_no' => null,
        ]);

        $response = ($this->printJob)([
            'document_type' => 'kot',
            'open_bill_id' => $bill->id,
        ], (string) Str::uuid())->assertCreated();

        $jobs = collect($response->json('data'));
        expect($jobs)->toHaveCount(2);

        $dapur = $jobs->firstWhere('station_key', 'kitchen');
        $bar = $jobs->firstWhere('station_key', 'bar');

        expect($dapur['printer']['id'])->toBe($kitchenPrinter->id)
            ->and($dapur['preview']['round_no'])->toBe(2)
            ->and(collect($dapur['preview']['items'])->pluck('name')->all())->toBe(['Nasi Goreng - Pedas'])
            ->and($dapur['preview']['items'][0]['qty'])->toBe(2)
            ->and($bar['printer']['id'])->toBe($barPrinter->id)
            ->and(collect($bar['preview']['items'])->pluck('name')->all())->toBe(['Es Teh - Jumbo']);

        foreach ($jobs as $job) {
            $bytes = base64_decode((string) $job['content_base64'], true);
            expect($bytes)->toContain('TIKET PESANAN')
                ->and($bytes)->toContain('--- RONDE 2 ---')
                ->and($bytes)->not->toContain('Rp')
                ->and($bytes)->not->toContain('Es Jeruk')
                ->and($bytes)->not->toContain(EscPosEncoder::CMD_PULSE);
        }

        $this->manager->update(['pin_code' => Hash::make('123456')]);
        ($this->printJob)([
            'document_type' => 'kot',
            'open_bill_id' => $bill->id,
            'round_no' => 99,
        ], (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors(['round_no']);
    });

    it('prints proforma and void documents for orders and open bill items', function () {
        $printer = ($this->makePrinter)();
        ($this->makeRoute)($printer);
        ($this->makeRoute)($printer, [
            'station_key' => 'void',
            'name' => 'Void',
            'document_type' => 'void',
        ]);

        $bill = OpenBill::factory()->create([
            'opened_by_shift_id' => $this->cashierShift->id,
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $this->channel->id,
            'opened_by_user_id' => $this->cashier->id,
            'bill_number' => 'BILL-PRO-1',
        ]);
        $item = OpenBillItem::factory()->create([
            'open_bill_id' => $bill->id,
            'origin_bill_id' => $bill->id,
            'product_variant_id' => $this->variant->id,
            'product_id' => $this->product->id,
            'product_name_snapshot' => 'Kopi Susu',
            'variant_name_snapshot' => 'Large',
            'quantity' => 2,
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => 1,
            'fired_at' => now(),
        ]);

        $proforma = ($this->printJob)([
            'document_type' => 'proforma',
            'open_bill_id' => $bill->id,
        ], (string) Str::uuid())->assertCreated();

        expect($proforma->json('data.0.document_type'))->toBe('proforma')
            ->and($proforma->json('data.0.preview.subtitle'))->toContain('BUKAN BUKTI PEMBAYARAN')
            ->and(base64_decode((string) $proforma->json('data.0.content_base64'), true))->toContain('BILL SEMENTARA');

        // Void of an order.
        $order = ($this->checkout)();
        $order->update([
            'status' => Order::STATUS_VOIDED,
            'voided_at' => now(),
            'voided_by' => $this->cashier->id,
            'void_reason' => 'Salah input pesanan',
        ]);

        $voidOrder = ($this->printJob)([
            'document_type' => 'void',
            'order_id' => $order->id,
        ], (string) Str::uuid())->assertCreated();

        expect($voidOrder->json('data.0.document_type'))->toBe('void')
            ->and($voidOrder->json('data.0.reference_type'))->toBe('order')
            ->and(base64_decode((string) $voidOrder->json('data.0.content_base64'), true))
            ->toContain('STRUK VOID')
            ->toContain('Salah input pesanan');

        // Void of one fired open bill item.
        $item->update([
            'status' => OpenBillItem::STATUS_VOIDED,
            'voided_at' => now(),
            'voided_by_user_id' => $this->cashier->id,
            'void_reason' => 'Tamu membatalkan item',
        ]);

        $voidItem = ($this->printJob)([
            'document_type' => 'void',
            'open_bill_item_id' => $item->id,
        ], (string) Str::uuid())->assertCreated();

        expect($voidItem->json('data.0.reference_type'))->toBe('open_bill_item')
            ->and($voidItem->json('data.0.reference_id'))->toBe($item->id)
            ->and(base64_decode((string) $voidItem->json('data.0.content_base64'), true))
            ->toContain('Tamu membatalkan item');
    });

    it('prints a cashier-safe blind shift report and a full report for managers', function () {
        $printer = ($this->makePrinter)();
        ($this->makeRoute)($printer);

        $setting = OutletReconciliationSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();
        expect((bool) $setting->blind_close_enabled)->toBeTrue();

        $cashierReport = ($this->printJob)([
            'document_type' => 'shift_report',
        ], (string) Str::uuid())->assertCreated();

        $cashierJob = $cashierReport->json('data.0');
        $cashierBytes = base64_decode((string) $cashierJob['content_base64'], true);
        expect($cashierJob['preview']['subtitle'])->toBe(['BLIND CLOSE - TANPA PERBANDINGAN'])
            ->and($cashierJob['reference_type'])->toBe('cashier_shift')
            ->and($cashierBytes)->toContain('LAPORAN SHIFT')
            ->and($cashierBytes)->toContain('Saldo Awal')
            ->and($cashierBytes)->toContain('Penjualan Tunai')
            ->and($cashierBytes)->not->toContain('Kas Seharusnya')
            ->and($cashierBytes)->not->toContain('Selisih');

        $managerReport = ($this->printJob)([
            'document_type' => 'shift_report',
            'shift_id' => $this->cashierShift->id,
        ], (string) Str::uuid(), $this->manager)->assertCreated();

        $managerJob = $managerReport->json('data.0');
        $managerBytes = base64_decode((string) $managerJob['content_base64'], true);
        expect($managerJob['preview']['subtitle'])->toBe([])
            ->and($managerBytes)->toContain('Kas Seharusnya')
            ->and($managerBytes)->toContain('Rp 500.000');

        // Turning blind close off exposes expected cash to the cashier.
        $setting->update(['blind_close_enabled' => false]);

        $openReport = ($this->printJob)([
            'document_type' => 'shift_report',
        ], (string) Str::uuid())->assertCreated();

        expect(base64_decode((string) $openReport->json('data.0.content_base64'), true))
            ->toContain('Kas Seharusnya');
    });
});

describe('pos reprint, open drawer and result reporting', function () {

    it('requires supervisor pin for cashier reprints when enabled and marks copies as reprints', function () {
        $printer = ($this->makePrinter)();
        ($this->makeRoute)($printer);

        $order = ($this->checkout)();
        $original = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], (string) Str::uuid())->assertCreated();

        $jobId = (int) $original->json('data.0.id');
        $originalBytes = base64_decode((string) $original->json('data.0.content_base64'), true);
        expect($originalBytes)->toContain(EscPosEncoder::CMD_PULSE);

        $dining = OutletDiningSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();
        $dining->update(['require_pin_for_reprint' => true]);

        ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/reprint", [
            'reason' => 'Cetak ulang pelanggan',
        ])->assertStatus(403)->assertJsonPath('code', 'supervisor_approval_required');

        ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/reprint", [
            'reason' => 'Cetak ulang pelanggan',
            'approval_username' => $this->manager->username,
            'approval_pin' => '000000',
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_supervisor_credentials');

        $reprint = ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/reprint", [
            'reason' => 'Cetak ulang pelanggan',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        $reprintJob = $reprint->json('data');
        $reprintBytes = base64_decode((string) $reprintJob['content_base64'], true);
        expect($reprintJob['is_reprint'])->toBeTrue()
            ->and($reprintJob['copy_number'])->toBe(2)
            ->and($reprintJob['source_job_id'])->toBe($jobId)
            ->and($reprintJob['approved_by'])->toBe($this->manager->id)
            ->and($reprintJob['reprint_reason'])->toBe('Cetak ulang pelanggan')
            ->and($reprintBytes)->toContain('*** CETAK ULANG ***')
            ->and($reprintBytes)->toContain('Salinan ke-2')
            ->and($reprintBytes)->toContain('Cetak ulang pelanggan')
            ->and($reprintBytes)->not->toContain(EscPosEncoder::CMD_PULSE)
            ->and($reprintJob['preview']['open_drawer'])->toBeFalse()
            ->and($reprintJob['events'][0]['event_type'])->toBe('reprinted')
            ->and($reprintJob['events'])->toHaveCount(1);

        $secondReprint = ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/reprint", [
            'reason' => 'Salinan kedua',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        expect($secondReprint->json('data.copy_number'))->toBe(3);

        // GET config advertises the pin requirement and active routing.
        $config = ($this->pos)('get', '/api/v1/pos/printing/config')->assertOk();
        expect($config->json('data.require_pin_for_reprint'))->toBeTrue()
            ->and($config->json('data.blind_close_enabled'))->toBeTrue()
            ->and($config->json('data.printers'))->toHaveCount(1)
            ->and($config->json('data.routes'))->toHaveCount(1);
    });

    it('opens the cash drawer with supervisor approval and rejects non-drawer printers', function () {
        $printer = ($this->makePrinter)(['supports_cash_drawer' => true]);
        ($this->makeRoute)($printer);

        ($this->pos)('post', '/api/v1/pos/printing/open-drawer', [
            'reason' => 'Kembalian pelanggan',
        ])->assertStatus(403)->assertJsonPath('code', 'supervisor_approval_required');

        $drawer = ($this->pos)('post', '/api/v1/pos/printing/open-drawer', [
            'reason' => 'Kembalian pelanggan',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        $job = $drawer->json('data');
        $bytes = base64_decode((string) $job['content_base64'], true);
        expect($job['document_type'])->toBe('open_drawer')
            ->and($job['approved_by'])->toBe($this->manager->id)
            ->and($job['preview']['open_drawer'])->toBeTrue()
            ->and($job['events'][0]['event_type'])->toBe('drawer_opened')
            ->and($bytes)->toContain(EscPosEncoder::CMD_PULSE)
            ->and($bytes)->toContain('BUKA LACI KAS');

        // Reprint of the drawer job is blocked server-side; per-job open-drawer works.
        ($this->pos)('post', '/api/v1/pos/print-jobs/'.$job['id'].'/reprint', [
            'reason' => 'Tes cetak ulang laci',
        ])->assertUnprocessable()->assertJsonValidationErrors(['document_type']);

        $order = ($this->checkout)();
        $receipt = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], (string) Str::uuid())->assertCreated();

        $fromJob = ($this->pos)('post', '/api/v1/pos/print-jobs/'.$receipt->json('data.0.id').'/open-drawer', [
            'reason' => 'Buka laci dari transaksi',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        expect($fromJob->json('data.reference_type'))->toBe('print_job')
            ->and($fromJob->json('data.reference_id'))->toBe($receipt->json('data.0.id'));

        $printer->update(['supports_cash_drawer' => false]);

        ($this->pos)('post', '/api/v1/pos/printing/open-drawer', [
            'reason' => 'Kembalian pelanggan',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors(['printer_id']);
    });

    it('records printed and failed results idempotently and protects events from mutation', function () {
        $printer = ($this->makePrinter)();
        ($this->makeRoute)($printer);

        $order = ($this->checkout)();
        $created = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], (string) Str::uuid())->assertCreated();

        $jobId = (int) $created->json('data.0.id');

        $failed = ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/result", [
            'status' => 'failed',
            'error_code' => 'printer_offline',
            'error_message' => 'Koneksi printer ditolak',
        ])->assertOk();

        expect($failed->json('data.status'))->toBe('failed')
            ->and($failed->json('data.attempts'))->toBe(1)
            ->and($failed->json('data.error_code'))->toBe('printer_offline');

        $printed = ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/result", [
            'status' => 'printed',
        ])->assertOk();

        expect($printed->json('data.status'))->toBe('printed')
            ->and($printed->json('data.attempts'))->toBe(2)
            ->and($printed->json('data.error_code'))->toBeNull()
            ->and($printed->json('data.printed_at'))->not->toBeNull()
            ->and($printed->json('data.events'))->toHaveCount(3);

        // Same status is an idempotent no-op; another change is a conflict.
        ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/result", ['status' => 'printed'])
            ->assertOk()
            ->assertJsonPath('data.attempts', 2);

        ($this->pos)('post', "/api/v1/pos/print-jobs/{$jobId}/result", ['status' => 'failed'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'printing_invalid_state');

        // Another cashier cannot report the job result.
        $otherCashier = $this->cashierForSecondShift();
        $otherJob = ($this->printJob)([
            'document_type' => 'receipt',
            'order_id' => $order->id,
        ], (string) Str::uuid(), $otherCashier)->assertCreated();

        $this->manager->update(['pin_code' => Hash::make('123456')]);
        ($this->pos)('post', '/api/v1/pos/print-jobs/'.$otherJob->json('data.0.id').'/result', [
            'status' => 'printed',
        ], [], $this->cashier)->assertForbidden();

        $event = PrintJobEvent::query()->where('print_job_id', $jobId)->firstOrFail();
        expect(fn () => $event->update(['event_type' => 'failed']))->toThrow(RuntimeException::class);
        expect(fn () => $event->delete())->toThrow(RuntimeException::class);
        expect(fn () => DB::statement('UPDATE print_job_events SET event_type = ? WHERE id = ?', ['failed', $event->id]))
            ->toThrow(QueryException::class);
        expect(fn () => DB::statement('DELETE FROM print_job_events WHERE id = ?', [$event->id]))
            ->toThrow(QueryException::class);
    });
});
