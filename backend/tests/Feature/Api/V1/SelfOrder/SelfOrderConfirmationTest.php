<?php

use App\Exceptions\PaymentIntentConflictException;
use App\Models\KdsStation;
use App\Models\KdsTicket;
use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\SalesChannel;
use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use App\Services\Dining\OpenBillService;
use App\Services\Payment\PaymentIntentBlockerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SelfOrderApiWorld;

uses(RefreshDatabase::class, SelfOrderApiWorld::class);

beforeEach(function () {
    $this->setUpSelfOrderWorld();

    $this->station = KdsStation::query()->create([
        'outlet_id' => $this->outlet->id,
        'code' => 'kitchen',
        'name' => 'Dapur',
        'role' => KdsStation::ROLE_KITCHEN,
        'linked_printer_id' => null,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => true,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
    ]);

    $this->pos = function (string $method, string $url, array $payload = [], array $headers = []) {
        $this->flushHeaders();
        Sanctum::actingAs($this->cashier);

        return $this->withHeaders($headers)->{$method.'Json'}($url, $payload);
    };

    $this->makeOpenBill = function (array $overrides = []): OpenBill {
        return OpenBill::factory()->create(array_merge([
            'outlet_id' => $this->outlet->id,
            'dining_table_id' => $this->table->id,
            'sales_channel_id' => $this->channel->id,
            'opened_by_shift_id' => $this->cashierShift->id,
            'opened_by_user_id' => $this->cashier->id,
            'status' => OpenBill::STATUS_OPEN,
        ], $overrides));
    };

    $this->makeIntent = function (OpenBill $bill, string $status): PaymentIntent {
        return PaymentIntent::query()->create([
            'uuid' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'created_by_user_id' => $this->cashier->id,
            'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
            'open_bill_id' => $bill->id,
            'open_bill_version' => $bill->version,
            'open_bill_fingerprint' => hash('sha256', 'self-order-test-bill-'.$bill->id),
            'provider' => PaymentIntent::PROVIDER_SANDBOX,
            'credential_profile_key' => 'sandbox_default',
            'payment_method' => PaymentIntent::METHOD_QRIS,
            'merchant_order_id' => 'SO-TEST-'.Str::upper(Str::random(12)),
            'amount' => '25000.00',
            'pricing_snapshot' => ['grand_total' => '25000.00'],
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
            'status' => $status,
            'version' => 0,
            'expires_at' => now()->addMinutes(10),
        ]);
    };
});

function makePendingSelfOrder($test, array $overrides = []): array
{
    $res = $test->submitPublic($test->selfOrderPayload($overrides))->assertCreated();
    $test->flushHeaders();

    $request = SelfOrderRequest::query()->where('request_code', $res->json('data.request.request_code'))->firstOrFail();

    return [$request, (string) $res->json('data.tracking_token')];
}

describe('cashier confirmation', function () {

    it('confirms a staged request into a new open bill, fires a self-order round and emits a flagged KDS ticket', function () {
        [$request, $tracking] = makePendingSelfOrder($this);

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/pos/self-orders')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('pending_count', 1)
            ->assertJsonPath('data.0.request_code', $request->request_code)
            ->assertJsonPath('data.0.items.0.name', $this->product->name);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm", [], [
            'Idempotency-Key' => (string) Str::uuid(),
        ])->assertOk()
            ->assertJsonPath('data.request.status', 'confirmed')
            ->assertJsonPath('data.request.open_bill_round_no', 1)
            ->assertJsonPath('data.open_bill_round_no', 1);

        $request->refresh();
        $bill = OpenBill::query()->findOrFail($request->open_bill_id);
        $item = OpenBillItem::query()->where('open_bill_id', $bill->id)->sole();
        $ticket = KdsTicket::query()->where('open_bill_id', $bill->id)->sole();

        expect($request->status)->toBe('confirmed')
            ->and($request->open_bill_round_no)->toBe(1)
            ->and($request->reviewed_by)->toBe($this->cashier->id)
            ->and((int) $bill->dining_table_id)->toBe($this->table->id)
            ->and((int) $bill->sales_channel_id)->toBe($this->channel->id)
            ->and($item->status)->toBe(OpenBillItem::STATUS_FIRED)
            ->and((int) $item->self_order_request_id)->toBe($request->id)
            ->and($item->notes)->toBe('Tanpa es')
            ->and($ticket->is_self_order)->toBeTrue()
            ->and(SelfOrderEvent::query()->where('event_type', 'request_confirmed')->where('self_order_request_id', $request->id)->count())->toBe(1);

        ($this->pos)('get', '/api/v1/pos/self-orders')
            ->assertOk()
            ->assertJsonPath('pending_count', 0);

        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.$tracking)
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.open_bill_round_no', 1);
        $this->flushHeaders();
    });

    it('reuses an existing open bill and only fires the self-order items, leaving cashier drafts intact', function () {
        $openBills = app(OpenBillService::class);
        $bill = $openBills->open($this->cashierShift->fresh(), [
            'channel_id' => $this->channel->id,
            'dining_table_id' => $this->table->id,
            'guest_label' => 'Meja Lama',
        ], $this->cashier);
        $draft = $openBills->addItem($this->cashierShift->fresh(), $bill, [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 2,
            'selected_option_ids' => [],
        ], $this->cashier);

        [$request] = makePendingSelfOrder($this);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm")->assertOk();

        $request->refresh();
        expect((int) $request->open_bill_id)->toBe((int) $bill->id)
            ->and($draft->fresh()->status)->toBe(OpenBillItem::STATUS_DRAFT)
            ->and($draft->fresh()->round_no)->toBeNull()
            ->and(OpenBillItem::query()->where('open_bill_id', $bill->id)->where('status', 'fired')->count())->toBe(1)
            ->and((int) $bill->fresh()->current_round_no)->toBe(1);
    });

    it('rejects with 409 price_changed_since_submit, keeps the request pending, and writes a failure event', function () {
        [$request] = makePendingSelfOrder($this);

        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->update(['price' => '30000.00']);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_changed_since_submit');

        expect($request->fresh()->status)->toBe('pending_confirmation')
            ->and(OpenBill::query()->count())->toBe(0)
            ->and(SelfOrderEvent::query()->where('event_type', 'request_confirm_failed')->where('self_order_request_id', $request->id)->where('payload->code', 'price_changed_since_submit')->exists())->toBeTrue();
    });

    it('rejects with 422 item_unavailable for unavailable items or insufficient stock and leaves it pending', function () {
        [$request] = makePendingSelfOrder($this);

        OutletProductVariant::query()->where('product_variant_id', $this->variant->id)->update(['is_available' => false]);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'item_unavailable');

        expect($request->fresh()->status)->toBe('pending_confirmation')
            ->and(OpenBill::query()->count())->toBe(0);

        OutletProductVariant::query()->where('product_variant_id', $this->variant->id)->update(['is_available' => true]);
        OutletIngredient::query()->where('raw_material_id', $this->material->id)->update(['stock_qty' => '0.0000']);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'item_unavailable');

        expect($request->fresh()->status)->toBe('pending_confirmation')
            ->and(OpenBill::query()->count())->toBe(0);
    });

    it('rejects confirmation when the bill is split, on another channel, or has pending/pending_review payment', function () {
        [$r1] = makePendingSelfOrder($this);
        $split = ($this->makeOpenBill)(['status' => OpenBill::STATUS_SPLIT]);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$r1->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('code', 'open_bill_locked_by_split');
        $split->delete();

        [$r2] = makePendingSelfOrder($this);
        $otherChannel = SalesChannel::factory()->create();
        $mismatch = ($this->makeOpenBill)(['sales_channel_id' => $otherChannel->id, 'channel_code_snapshot' => $otherChannel->code, 'channel_name_snapshot' => $otherChannel->name]);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$r2->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('code', 'open_bill_channel_mismatch');
        $mismatch->delete();
        OpenBillGroup::query()->where('dining_table_id', $this->table->id)->update(['closed_at' => now()]);

        [$r3] = makePendingSelfOrder($this);
        $bill = ($this->makeOpenBill)();
        $intent = ($this->makeIntent)($bill, PaymentIntent::STATUS_PENDING_REVIEW);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$r3->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('code', 'open_bill_has_pending_payment');

        expect(fn () => app(PaymentIntentBlockerService::class)->assertOpenBillClear($bill))
            ->toThrow(PaymentIntentConflictException::class);

        $intent->update([
            'status' => PaymentIntent::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by_user_id' => $this->cashier->id,
        ]);
        ($this->pos)('post', "/api/v1/pos/self-orders/{$r3->id}/confirm")->assertOk();
    });

    it('rejects expired requests and keeps expiry state/event', function () {
        [$request] = makePendingSelfOrder($this);
        SelfOrderRequest::query()->whereKey($request->id)->update(['expires_at' => now()->subMinute()]);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('code', 'self_order_request_expired');

        expect($request->fresh()->status)->toBe('expired')
            ->and(SelfOrderEvent::query()->where('event_type', 'request_expired')->where('self_order_request_id', $request->id)->count())->toBe(1);
    });

    it('lets cashier reject with a reason and exposes the rejected status to the guest and history', function () {
        [$request, $tracking] = makePendingSelfOrder($this);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/reject", ['reason' => 'Stok habis'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.reject_reason', 'Stok habis');

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/reject", ['reason' => 'Stok habis'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'self_order_invalid_state');

        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.$tracking)
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.reject_reason', 'Stok habis');

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/backoffice/self-order/requests?status=rejected')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.request_code', $request->request_code)
            ->assertJsonPath('data.0.reviewed_by', $this->cashier->username)
            ->assertJsonPath('data.0.items.0.name', $this->product->name);
        $this->flushHeaders();
    });

    it('requires a reason with valid length on reject', function () {
        [$request] = makePendingSelfOrder($this);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/reject", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        ($this->pos)('post', "/api/v1/pos/self-orders/{$request->id}/reject", ['reason' => 'x'])
            ->assertUnprocessable();
    });
});
