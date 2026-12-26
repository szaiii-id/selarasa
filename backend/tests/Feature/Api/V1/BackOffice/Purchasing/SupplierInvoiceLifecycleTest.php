<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserOutlet;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(RefreshDatabase::class);

function invCall(TestCase $test, string $method, string $path, array $data = [], array $headers = [], ?int $outletId = null): TestResponse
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

function invCreateSupplier(TestCase $test, int $outletId, array $overrides = []): array
{
    $code = $overrides['code'] ?? 'SUP-INV-'.strtoupper(bin2hex(random_bytes(2)));
    $payload = array_merge([
        'code' => $code,
        'name' => $overrides['name'] ?? 'Supplier Invoice '.$code,
        'payment_terms_days' => $overrides['payment_terms_days'] ?? 30,
    ], $overrides);

    $response = invCall($test, 'POST', '/suppliers', $payload, [], $outletId);
    $response->assertCreated();

    return $response->json('data');
}

function invCreateReceivedPo(
    TestCase $test,
    int $outletId,
    int $supplierId,
    array $materialIds,
    string $qty = '10',
    string $price = '100000',
    string $taxTreatment = PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE,
    string $taxPercent = '0',
    bool $isTaxInclusive = false,
    string $orderDate = '2026-12-20',
): array {
    $items = [];
    foreach ($materialIds as $materialId) {
        $items[] = [
            'raw_material_id' => (int) $materialId,
            'ordered_input_qty' => $qty,
            'unit_price_gross' => $price,
        ];
    }
    $po = invCall($test, 'POST', '/purchase-orders', [
        'supplier_id' => $supplierId,
        'order_date' => $orderDate,
        'tax_treatment' => $taxTreatment,
        'tax_percent_snapshot' => $taxPercent,
        'is_tax_inclusive' => $isTaxInclusive,
        'items' => $items,
    ], [], $outletId)->assertCreated()->json('data');

    invCall($test, 'POST', "/purchase-orders/{$po['id']}/issue", ['version' => 1], [], $outletId)->assertOk();

    $grItems = [];
    foreach ($po['items'] as $item) {
        $grItems[] = [
            'purchase_order_item_id' => (int) $item['id'],
            'received_input_qty' => $qty,
        ];
    }
    $gr = invCall($test, 'POST', '/goods-receipts', [
        'purchase_order_id' => $po['id'],
        'received_date' => '2026-12-22',
        'items' => $grItems,
    ], [], $outletId)->assertCreated()->json('data');
    invCall($test, 'POST', "/goods-receipts/{$gr['id']}/post", ['version' => 1], [
        'Idempotency-Key' => 'inv-gr-'.$gr['id'],
    ], $outletId)->assertOk();

    return ['po' => $po, 'po_item_id' => (int) $po['items'][0]['id'], 'gr' => $gr];
}

function invCreateInvoice(TestCase $test, int $outletId, int $poId, string $number, array $items, array $overrides = []): TestResponse
{
    $payload = array_merge([
        'purchase_order_id' => $poId,
        'invoice_number' => $number,
        'invoice_date' => '2026-12-20',
        'items' => $items,
    ], $overrides);

    return invCall($test, 'POST', '/invoices', $payload, [], $outletId);
}

function invPay(TestCase $test, int $outletId, int $invoiceId, string $amount, string $key, array $overrides = []): TestResponse
{
    $payload = array_merge([
        'amount' => $amount,
        'payment_method' => 'bank_transfer',
        'payment_date' => '2026-12-25',
        'reference_number' => 'TRX-'.$key,
    ], $overrides);

    return invCall($test, 'POST', "/invoices/{$invoiceId}/payments", $payload, [
        'Idempotency-Key' => $key,
    ], $outletId);
}

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletId = (int) $this->outlet->id;

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'inv_admin']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'inv_manager']);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'inv_inventory']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'inv_cashier']);
    $this->kitchen = User::factory()->create(['role' => Role::Kitchen->value, 'is_active' => true, 'username' => 'inv_kitchen']);

    foreach ([$this->manager, $this->inventory, $this->cashier, $this->kitchen] as $user) {
        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $this->outletId,
            'is_primary' => true,
        ]);
    }

    $this->category = RawMaterialCategory::factory()->create();
    $this->gram = Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-INV-001',
        'name' => 'Bahan Invoice',
        'base_unit_id' => $this->gram->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs($this->admin);
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

describe('supplier invoice lifecycle', function () {
    it('creates invoices from received qty, enforces partial unique numbers and restores on void', function () {
        $supplier = invCreateSupplier($this, $this->outletId, ['payment_terms_days' => 30]);
        $setup = invCreateReceivedPo($this, $this->outletId, (int) $supplier['id'], [$this->material->id]);
        $po = $setup['po'];
        $poItemId = $setup['po_item_id'];

        $invoice1 = invCreateInvoice($this, $this->outletId, (int) $po['id'], 'INV-001', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '6',
        ]])->assertCreated();

        $invoice1Id = (int) $invoice1->json('data.id');
        expect($invoice1->json('data.invoice_number'))->toBe('INV-001')
            ->and($invoice1->json('data.normalized_invoice_number'))->toBe('INV-001')
            ->and($invoice1->json('data.status'))->toBe(SupplierInvoice::STATUS_UNPAID)
            ->and($invoice1->json('data.invoice_date'))->toBe('2026-12-20')
            ->and($invoice1->json('data.due_date'))->toBe('2027-01-19')
            ->and($invoice1->json('data.grand_total'))->toBe('600000.00')
            ->and($invoice1->json('data.paid_amount'))->toBe('0.00')
            ->and($invoice1->json('data.remaining_amount'))->toBe('600000.00')
            ->and($invoice1->json('data.items.0.billed_input_qty'))->toBe('6.0000')
            ->and($invoice1->json('data.items.0.price_variance'))->toBe('0.00');
        expect(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('6.0000');

        // Duplicate active supplier invoice number is normalized for case/whitespace.
        invCreateInvoice($this, $this->outletId, (int) $po['id'], '  inv-001  ', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
        ]])->assertStatus(409)->assertJsonPath('code', 'duplicate_invoice_number');
        expect(SupplierInvoice::query()->count())->toBe(1);

        // Overbilling more than received - invoiced is rejected atomically.
        invCreateInvoice($this, $this->outletId, (int) $po['id'], 'INV-002', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '5',
        ]])->assertStatus(409)
            ->assertJsonPath('code', 'invoice_exceeds_goods_receipt')
            ->assertJsonPath('details.0.available', '4.0000')
            ->assertJsonPath('details.0.requested', '5.0000');
        expect(SupplierInvoice::query()->count())->toBe(1)
            ->and(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('6.0000');

        $invoice2 = invCreateInvoice($this, $this->outletId, (int) $po['id'], 'INV-002', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '4',
        ]])->assertCreated();
        expect(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('10.0000');

        // Partial payment blocks invoice void until the payment is voided.
        $payment = invPay($this, $this->outletId, $invoice1Id, '100000', 'inv-pay-void-flow')->assertCreated();
        $invoiceVersion = (int) $payment->json('invoice.version');
        invCall($this, 'POST', "/invoices/{$invoice1Id}/void", [
            'version' => $invoiceVersion,
            'reason' => 'Salah input',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'invoice_not_voidable');

        $paymentId = (int) $payment->json('data.id');
        $voidPayment = invCall($this, 'POST', "/payments/{$paymentId}/void", [
            'version' => 1,
            'reason' => 'Salah transfer',
        ], [], $this->outletId)->assertOk();
        expect($voidPayment->json('data.status'))->toBe(SupplierPayment::STATUS_VOIDED)
            ->and($voidPayment->json('invoice.status'))->toBe(SupplierInvoice::STATUS_UNPAID)
            ->and($voidPayment->json('invoice.paid_amount'))->toBe('0.00');

        $voidInvoice = invCall($this, 'POST', "/invoices/{$invoice1Id}/void", [
            'version' => (int) $voidPayment->json('invoice.version'),
            'reason' => 'Dobel input',
        ], [], $this->outletId)->assertOk();
        expect($voidInvoice->json('data.status'))->toBe(SupplierInvoice::STATUS_VOIDED)
            ->and($voidInvoice->json('data.void_reason'))->toBe('Dobel input');
        expect(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('4.0000');

        // Re-input the same invoice number after void succeeds.
        invCreateInvoice($this, $this->outletId, (int) $po['id'], 'inv-001', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
        ]])->assertCreated();
        expect(SupplierInvoice::query()->where('status', SupplierInvoice::STATUS_VOIDED)->count())->toBe(1)
            ->and(SupplierInvoice::query()->where('status', SupplierInvoice::STATUS_UNPAID)->count())->toBe(2)
            ->and(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('5.0000');

        expect(SupplierInvoice::query()->findOrFail($invoice2->json('data.id'))->status)->toBe(SupplierInvoice::STATUS_UNPAID);
    });

    it('handles payments with idempotency, overpayment guard, void restore and immutable rows', function () {
        $supplier = invCreateSupplier($this, $this->outletId);
        $setup = invCreateReceivedPo($this, $this->outletId, (int) $supplier['id'], [$this->material->id], '1', '1000000');
        $poItemId = $setup['po_item_id'];
        $invoice = invCreateInvoice($this, $this->outletId, (int) $setup['po']['id'], 'INV-PAY-1', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
        ]])->assertCreated()->json('data');
        $invoiceId = (int) $invoice['id'];

        // Idempotency-Key header is mandatory.
        invCall($this, 'POST', "/invoices/{$invoiceId}/payments", [
            'amount' => '600000',
            'payment_method' => 'bank_transfer',
            'payment_date' => '2026-12-25',
        ], [], $this->outletId)->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);

        $pay1 = invPay($this, $this->outletId, $invoiceId, '600000', 'pay-key-1')->assertCreated();
        $payment1Id = (int) $pay1->json('data.id');
        expect($pay1->json('data.status'))->toBe(SupplierPayment::STATUS_POSTED)
            ->and($pay1->json('data.amount'))->toBe('600000.00')
            ->and($pay1->json('invoice.paid_amount'))->toBe('600000.00')
            ->and($pay1->json('invoice.status'))->toBe(SupplierInvoice::STATUS_PARTIALLY_PAID)
            ->and($pay1->json('invoice.remaining_amount'))->toBe('400000.00');

        $replay = invPay($this, $this->outletId, $invoiceId, '600000', 'pay-key-1')->assertOk();
        expect($replay->headers->get('Idempotent-Replay'))->toBe('true')
            ->and(SupplierPayment::query()->count())->toBe(1);
        invPay($this, $this->outletId, $invoiceId, '500000', 'pay-key-1')
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');

        // Overpayment leaves state untouched.
        invPay($this, $this->outletId, $invoiceId, '500000', 'pay-key-over')
            ->assertStatus(409)->assertJsonPath('code', 'invoice_overpayment');
        expect(SupplierPayment::query()->count())->toBe(1)
            ->and(SupplierInvoice::query()->findOrFail($invoiceId)->paid_amount)->toBe('600000.00');

        $pay2 = invPay($this, $this->outletId, $invoiceId, '400000', 'pay-key-2')->assertCreated();
        expect($pay2->json('invoice.paid_amount'))->toBe('1000000.00')
            ->and($pay2->json('invoice.status'))->toBe(SupplierInvoice::STATUS_PAID)
            ->and($pay2->json('invoice.remaining_amount'))->toBe('0.00');
        $payment2Id = (int) $pay2->json('data.id');
        $payment2Version = (int) $pay2->json('data.version');

        // Void requires reason and updates invoice status; voided payment cannot be mutated or deleted.
        invCall($this, 'POST', "/payments/{$payment1Id}/void", ['version' => 1], [], $this->outletId)->assertStatus(422);
        $void1 = invCall($this, 'POST', "/payments/{$payment1Id}/void", [
            'version' => 1,
            'reason' => 'Salah transfer',
        ], [], $this->outletId)->assertOk();
        expect($void1->json('data.status'))->toBe(SupplierPayment::STATUS_VOIDED)
            ->and($void1->json('invoice.paid_amount'))->toBe('400000.00')
            ->and($void1->json('invoice.status'))->toBe(SupplierInvoice::STATUS_PARTIALLY_PAID);
        invCall($this, 'POST', "/payments/{$payment1Id}/void", [
            'version' => 2,
            'reason' => 'Ulang',
        ], [], $this->outletId)->assertStatus(409)->assertJsonPath('code', 'invalid_status');

        $void2 = invCall($this, 'POST', "/payments/{$payment2Id}/void", [
            'version' => $payment2Version,
            'reason' => 'Koreksi',
        ], [], $this->outletId)->assertOk();
        expect($void2->json('invoice.paid_amount'))->toBe('0.00')
            ->and($void2->json('invoice.status'))->toBe(SupplierInvoice::STATUS_UNPAID);

        // DB triggers block payment delete, amount/method changes, and voided payment updates.
        expect(fn () => DB::transaction(fn () => DB::table('supplier_payments')->where('id', $payment1Id)->update(['amount' => '1.00'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('supplier_payments')->where('id', $payment1Id)->delete()))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('supplier_payments')->where('id', $payment2Id)->update(['payment_method' => 'cash'])))
            ->toThrow(QueryException::class);
    });

    it('requires variance_reason for pre-PPN price variance and never revalues WAC', function () {
        $supplier = invCreateSupplier($this, $this->outletId);
        $setup = invCreateReceivedPo(
            $this,
            $this->outletId,
            (int) $supplier['id'],
            [$this->material->id],
            '1',
            '100000',
            PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE,
            '11',
        );
        $poItemId = $setup['po_item_id'];
        $poId = (int) $setup['po']['id'];

        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '1.0000',
            'wac_unit_cost' => '111000.0000',
            'inventory_value' => '111000.0000',
        ]);
        $movementCount = StockMovement::query()->count();

        invCreateInvoice($this, $this->outletId, $poId, 'INV-VAR-1', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
            'unit_price_gross' => '110000',
        ]])->assertStatus(422)->assertJsonValidationErrors(['variance_reason']);
        expect(SupplierInvoice::query()->count())->toBe(0)
            ->and(PurchaseOrderItem::query()->findOrFail($poItemId)->invoiced_input_qty)->toBe('0.0000');

        $invoice = invCreateInvoice($this, $this->outletId, $poId, 'INV-VAR-1', [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
            'unit_price_gross' => '110000',
        ]], ['variance_reason' => 'Harga bahan naik dari supplier'])->assertCreated();

        // Variance compares DPP (before PPN): 110000 - 100000 = 10000, not 11100.
        expect($invoice->json('data.price_variance_total'))->toBe('10000.00')
            ->and($invoice->json('data.variance_reason'))->toBe('Harga bahan naik dari supplier')
            ->and($invoice->json('data.dpp_total'))->toBe('110000.00')
            ->and($invoice->json('data.tax_total'))->toBe('12100.00')
            ->and($invoice->json('data.grand_total'))->toBe('122100.00');

        // No retroactive WAC revaluation or new stock movement.
        $this->assertDatabaseHas('outlet_ingredients', [
            'outlet_id' => $this->outletId,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '1.0000',
            'wac_unit_cost' => '111000.0000',
            'inventory_value' => '111000.0000',
        ]);
        expect(StockMovement::query()->count())->toBe($movementCount);
    });

    it('protects voided invoices and their items with database triggers', function () {
        $supplier = invCreateSupplier($this, $this->outletId);
        $setup = invCreateReceivedPo($this, $this->outletId, (int) $supplier['id'], [$this->material->id], '1', '1000');
        $invoice = invCreateInvoice($this, $this->outletId, (int) $setup['po']['id'], 'INV-TRG-1', [[
            'purchase_order_item_id' => $setup['po_item_id'],
            'billed_input_qty' => '1',
        ]])->assertCreated()->json('data');

        invCall($this, 'POST', "/invoices/{$invoice['id']}/void", [
            'version' => 1,
            'reason' => 'Tidak jadi',
        ], [], $this->outletId)->assertOk();

        $invoiceId = (int) $invoice['id'];
        $itemId = (int) $invoice['items'][0]['id'];
        expect(fn () => DB::transaction(fn () => DB::table('supplier_invoices')->where('id', $invoiceId)->update(['notes' => 'x'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('supplier_invoices')->where('id', $invoiceId)->delete()))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('supplier_invoice_items')->where('id', $itemId)->update(['notes' => 'x'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('supplier_invoice_items')->where('id', $itemId)->delete()))
            ->toThrow(QueryException::class);
    });
});

describe('ap aging, exports and rbac', function () {
    it('buckets unpaid and partially paid invoices by due date using outlet business date', function () {
        $supplier = invCreateSupplier($this, $this->outletId, ['payment_terms_days' => 0]);
        $setup = invCreateReceivedPo(
            $this,
            $this->outletId,
            (int) $supplier['id'],
            [$this->material->id],
            '10',
            '100000',
            PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE,
            '0',
            false,
            '2026-07-01',
        );
        $poId = (int) $setup['po']['id'];
        $poItemId = $setup['po_item_id'];

        $make = function (string $number, string $dueDate, string $qty = '1') use ($poId, $poItemId): array {
            return invCreateInvoice($this, $this->outletId, $poId, $number, [[
                'purchase_order_item_id' => $poItemId,
                'billed_input_qty' => $qty,
            ]], [
                'invoice_date' => '2026-07-10',
                'due_date' => $dueDate,
            ])->assertCreated()->json('data');
        };

        $make('AP-NOT-DUE', '2027-01-20');
        $make('AP-1-7', '2027-01-10');
        $make('AP-8-30', '2027-01-01');
        $inv4 = $make('AP-31-60', '2026-12-01');
        $make('AP-61-PLUS', '2026-10-01');
        $paidFull = $make('AP-PAID', '2026-09-01');
        $voided = $make('AP-VOID', '2026-09-01');

        $voidedId = (int) $voided['id'];
        invCall($this, 'POST', "/invoices/{$voidedId}/void", [
            'version' => 1,
            'reason' => 'Batal tagihan',
        ], [], $this->outletId)->assertOk();

        invPay($this, $this->outletId, (int) $inv4['id'], '40000', 'ap-pay-partial', [
            'payment_date' => '2026-08-01',
        ])->assertCreated();
        invPay($this, $this->outletId, (int) $paidFull['id'], '100000', 'ap-pay-full', [
            'payment_date' => '2026-08-01',
        ])->assertCreated();

        $aging = invCall($this, 'GET', '/ap-aging?as_of_date=2027-01-15', [], [], $this->outletId)
            ->assertOk()
            ->assertJsonPath('as_of_date', '2027-01-15')
            ->assertJsonPath('timezone', $this->outlet->timezone)
            ->assertJsonPath('buckets.not_due.invoice_count', 1)
            ->assertJsonPath('buckets.not_due.remaining_amount', '100000.00')
            ->assertJsonPath('buckets.overdue_1_7.invoice_count', 1)
            ->assertJsonPath('buckets.overdue_1_7.remaining_amount', '100000.00')
            ->assertJsonPath('buckets.overdue_8_30.invoice_count', 1)
            ->assertJsonPath('buckets.overdue_8_30.remaining_amount', '100000.00')
            ->assertJsonPath('buckets.overdue_31_60.invoice_count', 1)
            ->assertJsonPath('buckets.overdue_31_60.remaining_amount', '60000.00')
            ->assertJsonPath('buckets.overdue_61_plus.invoice_count', 1)
            ->assertJsonPath('buckets.overdue_61_plus.remaining_amount', '100000.00')
            ->assertJsonPath('totals.invoice_count', 5)
            ->assertJsonPath('totals.grand_total', '500000.00')
            ->assertJsonPath('totals.paid_amount', '40000.00')
            ->assertJsonPath('totals.remaining_amount', '460000.00');

        $rows = collect($aging->json('data'));
        expect($rows)->toHaveCount(5)
            ->and($rows->pluck('invoice_number')->contains('AP-PAID'))->toBeFalse()
            ->and($rows->pluck('invoice_number')->contains('AP-VOID'))->toBeFalse();
        $row = $rows->firstWhere('invoice_number', 'AP-31-60');
        expect($row['bucket'])->toBe('overdue_31_60')
            ->and($row['days_overdue'])->toBe(45)
            ->and($row['remaining_amount'])->toBe('60000.00');

        $csv = invCall($this, 'GET', '/ap-aging/export?as_of_date=2027-01-15', [], [], $this->outletId)->assertOk();
        expect($csv->headers->get('Content-Type'))->toContain('text/csv');
        expect($csv->headers->get('Content-Disposition'))->toContain('ap-aging-');
        $content = $csv->streamedContent();
        expect($content)->toContain('AP-31-60')
            ->and($content)->toContain('60000.00')
            ->and($content)->not->toContain('AP-VOID');
    });

    it('uses WIB vs WITA local date for default AP aging as_of_date', function () {
        $wib = Outlet::factory()->create([
            'code' => 'OUT-WIB',
            'name' => 'Outlet WIB',
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
        ]);
        $wita = Outlet::factory()->create([
            'code' => 'OUT-WITA',
            'name' => 'Outlet WITA',
            'timezone' => 'Asia/Makassar',
            'is_active' => true,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-26 16:30:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-26 16:30:00', 'UTC'));

        $supplier = invCreateSupplier($this, (int) $wib->id, ['payment_terms_days' => 0]);
        foreach ([$wib, $wita] as $outlet) {
            $setup = invCreateReceivedPo(
                $this,
                (int) $outlet->id,
                (int) $supplier['id'],
                [$this->material->id],
                '1',
                '100000',
                PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE,
                '0',
                false,
                '2026-12-01',
            );
            invCreateInvoice($this, (int) $outlet->id, (int) $setup['po']['id'], 'TZ-'.$outlet->code, [[
                'purchase_order_item_id' => $setup['po_item_id'],
                'billed_input_qty' => '1',
            ]], [
                'invoice_date' => '2026-12-20',
                'due_date' => '2026-12-26',
            ])->assertCreated();
        }

        $wibResponse = invCall($this, 'GET', '/ap-aging', [], [], (int) $wib->id)
            ->assertOk()
            ->assertJsonPath('as_of_date', '2026-12-26')
            ->assertJsonPath('timezone', 'Asia/Jakarta')
            ->assertJsonPath('buckets.not_due.invoice_count', 1)
            ->assertJsonPath('buckets.overdue_1_7.invoice_count', 0);

        $witaResponse = invCall($this, 'GET', '/ap-aging', [], [], (int) $wita->id)
            ->assertOk()
            ->assertJsonPath('as_of_date', '2026-12-27')
            ->assertJsonPath('timezone', 'Asia/Makassar')
            ->assertJsonPath('buckets.not_due.invoice_count', 0)
            ->assertJsonPath('buckets.overdue_1_7.invoice_count', 1)
            ->assertJsonPath('data.0.days_overdue', 1);

        expect($wibResponse->json('data.0.bucket'))->toBe('not_due')
            ->and($witaResponse->json('data.0.bucket'))->toBe('overdue_1_7');
    });

    it('escapes CSV formula injection, enforces the 10.000 row export limit and rbac', function () {
        $supplier = invCreateSupplier($this, $this->outletId, ['name' => '=SUM(1,2)']);
        $setup = invCreateReceivedPo($this, $this->outletId, (int) $supplier['id'], [$this->material->id], '2', '100000');
        invCreateInvoice($this, $this->outletId, (int) $setup['po']['id'], '=CMD()', [[
            'purchase_order_item_id' => $setup['po_item_id'],
            'billed_input_qty' => '1',
        ]], ['notes' => '+SUM(A1:A2)'])->assertCreated();

        $csv = invCall($this, 'GET', '/invoices/export', [], [], $this->outletId)->assertOk();
        expect($csv->headers->get('Content-Type'))->toContain('text/csv');
        expect($csv->headers->get('Content-Disposition'))->toContain('supplier-invoices-');
        $content = $csv->streamedContent();
        expect($content)->toContain("'=SUM(1,2)")
            ->and($content)->toContain("'=CMD()")
            ->and($content)->toContain("'+SUM(A1:A2)");

        // Inventory/cashier/kitchen are denied invoice, payment and AP aging routes.
        foreach ([$this->inventory, $this->cashier, $this->kitchen] as $user) {
            Sanctum::actingAs($user);
            foreach (['/invoices', '/payments', '/ap-aging', '/invoices/export', '/ap-aging/export'] as $path) {
                invCall($this, 'GET', $path, [], [], $this->outletId)->assertStatus(403);
            }
            invCall($this, 'POST', '/invoices', [], [], $this->outletId)->assertStatus(403);
            invCall($this, 'POST', '/invoices/1/payments', [], [], $this->outletId)->assertStatus(403);
        }

        // Manager can read; admin GET on inactive outlet is read-only audit.
        Sanctum::actingAs($this->manager);
        invCall($this, 'GET', '/invoices', [], [], $this->outletId)->assertOk();
        invCall($this, 'GET', '/payments', [], [], $this->outletId)->assertOk();

        Sanctum::actingAs($this->admin);
        $this->outlet->update(['is_active' => false]);
        invCall($this, 'GET', '/ap-aging', [], [], $this->outletId)->assertOk();
        invCall($this, 'POST', '/invoices', [
            'purchase_order_id' => $setup['po']['id'],
            'invoice_number' => 'INACTIVE-OUTLET',
            'items' => [['purchase_order_item_id' => $setup['po_item_id'], 'billed_input_qty' => '1']],
        ], [], $this->outletId)->assertStatus(409);
        $this->outlet->update(['is_active' => true]);

        // Export limit: 10.001 rows are rejected with export_limit_exceeded.
        $actorId = (string) $this->admin->id;
        DB::statement(
            "INSERT INTO supplier_invoices (
                invoice_number, normalized_invoice_number, outlet_id, supplier_id, purchase_order_id,
                status, invoice_date, due_date, created_by, version, created_at, updated_at
            )
            SELECT 'BULK-' || g, 'BULK-' || g, ?, ?, ?, 'unpaid', '2026-12-20', '2026-12-20', ?, 1, now(), now()
            FROM generate_series(1, 10000) AS g",
            [$this->outletId, $supplier['id'], $setup['po']['id'], $actorId],
        );
        invCall($this, 'GET', '/invoices/export', [], [], $this->outletId)
            ->assertStatus(422)
            ->assertJsonPath('code', 'export_limit_exceeded');
        invCall($this, 'GET', '/ap-aging/export', [], [], $this->outletId)
            ->assertStatus(422)
            ->assertJsonPath('code', 'export_limit_exceeded');
    });
});
