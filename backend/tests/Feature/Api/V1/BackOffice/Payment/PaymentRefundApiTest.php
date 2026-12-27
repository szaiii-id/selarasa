<?php

use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function refundFlowWebhook($test, array $payload)
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return $test->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
    ], $raw);
}

function refundFlowCreateIntent($test, int $channelId, int $variantId): PaymentIntent
{
    $response = $test->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/pos/payment-intents', [
            'source_type' => 'direct_checkout',
            'sales_channel_id' => $channelId,
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
        ])->assertCreated();
    $test->flushHeaders();

    return PaymentIntent::query()->where('uuid', $response->json('data.uuid'))->firstOrFail();
}

function refundFlowSettle($test, int $channelId, int $variantId, string $grossAmount = '25000.00'): array
{
    $intent = refundFlowCreateIntent($test, $channelId, $variantId);

    refundFlowWebhook($test, [
        'event_id' => 'evt-'.Str::lower(Str::random(10)),
        'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id,
        'gross_amount' => $grossAmount,
        'status' => 'settlement',
    ])->assertOk();

    $intent->refresh();

    return [$intent, $intent->settled_order_id !== null ? Order::query()->findOrFail($intent->settled_order_id) : null];
}

function refundFlowPost($test, string $uuid, array $payload, ?string $key = null)
{
    $response = $test->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->postJson("/api/v1/backoffice/payments/intents/{$uuid}/refunds", $payload);
    $test->flushHeaders();

    return $response;
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'Asia/Makassar'));
    $this->setUpOrderApiWorld();

    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'qris_mode' => OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
    ]);

    $this->managerId = assignOutlet($this->manager)->id;
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('Back Office payment intent access and queue', function () {

    it('denies cashier/inventory and lets manager/admin use intent endpoints', function () {
        Sanctum::actingAs($this->cashier);
        [$intent] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/payments/intents')->assertForbidden();
        $this->getJson('/api/v1/backoffice/payments/intents/'.$intent->uuid)->assertForbidden();
        $this->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/retry-settle')->assertForbidden();

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/payments/intents')->assertForbidden();

        Sanctum::actingAs($this->manager);
        $response = $this->getJson('/api/v1/backoffice/payments/intents?status=settled')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.uuid', $intent->uuid)
            ->assertJsonPath('data.0.status', 'settled')
            ->assertJsonPath('data.0.refund_status', 'none');

        $json = json_encode($response->json(), JSON_THROW_ON_ERROR);
        expect($json)->not->toContain('qr_string')
            ->and($json)->not->toContain('qr_image_url');

        $show = $this->getJson('/api/v1/backoffice/payments/intents/'.$intent->uuid)->assertOk();
        expect(json_encode($show->json(), JSON_THROW_ON_ERROR))->not->toContain('qr_string');
    });

    it('filters queue by unsettled, mismatch, post-close settlement, refund state and search', function () {
        Sanctum::actingAs($this->cashier);
        [$settled] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);
        [$mismatch] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id, '24000.00');

        // Simulate a post-shift-close settled intent directly on an extra captured intent.
        $late = refundFlowCreateIntent($this, (int) $this->channel->id, (int) $this->variant->id);
        DB::table('payment_intents')->where('id', $late->id)->update([
            'status' => PaymentIntent::STATUS_SETTLED,
            'captured_amount' => '25000.00',
            'captured_at' => now(),
            'settled_at' => now(),
            'settled_after_shift_close' => true,
        ]);

        Sanctum::actingAs($this->admin);

        $unsettled = $this->getJson('/api/v1/backoffice/payments/intents?unsettled=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.uuid', $mismatch->uuid)
            ->assertJsonPath('data.0.refund_status', 'none');

        $this->getJson('/api/v1/backoffice/payments/intents?unresolved=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/backoffice/payments/intents?amount_mismatch=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.uuid', $mismatch->uuid);
        $this->getJson('/api/v1/backoffice/payments/intents?settled_after_shift_close=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.uuid', $late->uuid);
        $this->getJson('/api/v1/backoffice/payments/intents?search='.urlencode($settled->merchant_order_id))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.uuid', $settled->uuid);
        $this->getJson('/api/v1/backoffice/payments/intents?has_refunds=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Sanity: qr_string never leaks even when resource has refunds loaded.
        expect(json_encode($unsettled->json(), JSON_THROW_ON_ERROR))->not->toContain('qr_string');
    });

    it('isolates intents by outlet and blocks mutations on inactive outlets', function () {
        Sanctum::actingAs($this->cashier);
        [$intent] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        $other = Outlet::factory()->create();
        $row = $intent->replicate(['settled_order_id']);
        $row->uuid = (string) Str::uuid();
        $row->outlet_id = $other->id;
        $row->merchant_order_id = 'SR-OTHER-'.strtoupper(Str::random(8));
        $row->external_payment_id = null;
        $row->qr_string = null;
        $row->qr_image_url = null;
        $row->settled_order_id = null;
        $row->idempotency_key = (string) Str::uuid();
        $row->status = PaymentIntent::STATUS_SETTLED;
        $row->save();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/backoffice/payments/intents/'.$row->uuid)->assertNotFound();
        refundFlowPost($this, $row->uuid, [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Cross outlet attempt',
        ])->assertNotFound();

        $inactive = Outlet::factory()->inactive()->create();

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->getJson('/api/v1/backoffice/payments/intents')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/retry-settle')
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/refunds', [
                'refund_type' => 'full',
                'amount' => '25000.00',
                'reason' => 'Inactive outlet test',
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');

        $this->flushHeaders();

        // Manager assigned only to outlet A is denied access to outlet B.
        Sanctum::actingAs($this->manager);
        $this->withHeader('X-Outlet-Id', (string) $other->id)
            ->getJson('/api/v1/backoffice/payments/intents')
            ->assertForbidden();
        $this->flushHeaders();
    });

    it('retries TX2 settlement for captured intents and rejects other states', function () {
        Sanctum::actingAs($this->cashier);
        $intent = refundFlowCreateIntent($this, (int) $this->channel->id, (int) $this->variant->id);

        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/retry-settle')
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_intent_state');

        // Simulate crash between TX1 capture and TX2 settlement.
        DB::table('payment_intents')->where('id', $intent->id)->update([
            'status' => PaymentIntent::STATUS_CAPTURED,
            'captured_amount' => '25000.00',
            'captured_at' => now(),
        ]);

        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/retry-settle')
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settled_order_id', fn ($value) => is_int($value) && $value > 0);

        expect(Order::query()->whereKey($intent->fresh()->settled_order_id)->exists())->toBeTrue();
    });
});

describe('Back Office refunds', function () {

    it('creates a full API refund, replays idempotently and enforces amount limits', function () {
        Sanctum::actingAs($this->cashier);
        [$intent] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        Sanctum::actingAs($this->admin);
        $key = (string) Str::uuid();

        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'full',
            'amount' => '24000.00',
            'reason' => 'Full label with partial amount',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'full_refund_amount_mismatch');

        expect(PaymentRefund::query()->where('payment_intent_id', $intent->id)->count())->toBe(0);

        $response = refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Customer cancelled',
        ], $key)
            ->assertCreated()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.resolution_mode', 'api')
            ->assertJsonPath('data.refund_type', 'full')
            ->assertJsonPath('data.amount', '25000.00')
            ->assertJsonPath('data.payment_intent_uuid', $intent->uuid)
            ->assertHeaderMissing('Idempotent-Replay');

        $uuid = (string) $response->json('data.uuid');
        expect($response->json('data.succeeded_at'))->not->toBeNull()
            ->and($response->json('data.refund_key'))->toStartWith('RF-');

        // Same key + same payload replays the same refund.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Customer cancelled',
        ], $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replay', 'true')
            ->assertJsonPath('data.uuid', $uuid);

        // Same key + different payload conflicts.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'full',
            'amount' => '24000.00',
            'reason' => 'Changed payload',
        ], $key)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');

        // Cumulative refund exceeds captured_amount.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '1.00',
            'reason' => 'Extra',
        ])->assertStatus(409)->assertJsonPath('code', 'refund_exceeds_amount');

        $intent->refresh();
        expect($intent->refunds()->count())->toBe(1);

        // Intent resource rolls up refund_status and totals.
        $this->getJson('/api/v1/backoffice/payments/intents/'.$intent->uuid)
            ->assertOk()
            ->assertJsonPath('data.refund_status', 'refunded')
            ->assertJsonPath('data.refund_succeeded_total', '25000.00')
            ->assertJsonPath('data.refund_outstanding_total', '0.00');

        $this->getJson('/api/v1/backoffice/payments/intents?has_refunds=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    });

    it('rejects refunds for pending intents and enforces captured_unsettled full-refund rules', function () {
        Sanctum::actingAs($this->cashier);
        [$unsettled] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id, '24000.00');
        $pending = refundFlowCreateIntent($this, (int) $this->channel->id, (int) $this->variant->id);

        expect($unsettled->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($unsettled->captured_amount)->toBe('24000.00')
            ->and($unsettled->settled_order_id)->toBeNull();

        Sanctum::actingAs($this->admin);

        refundFlowPost($this, $pending->uuid, [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Pending intent',
        ])->assertStatus(409)->assertJsonPath('code', 'invalid_intent_state');

        refundFlowPost($this, $unsettled->uuid, [
            'refund_type' => 'partial',
            'amount' => '12000.00',
            'reason' => 'Partial on unsettled',
        ])->assertUnprocessable()->assertJsonPath('code', 'partial_refund_requires_order');

        refundFlowPost($this, $unsettled->uuid, [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Wrong full amount',
        ])->assertUnprocessable()->assertJsonPath('code', 'unsettled_refund_must_be_full');

        refundFlowPost($this, $unsettled->uuid, [
            'refund_type' => 'full',
            'amount' => '24000.00',
            'reason' => 'Full captured_unsettled refund',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.resolution_mode', 'api');

        // Once fully refunded, admin can resolve the queue row without a note.
        $this->postJson('/api/v1/backoffice/payments/intents/'.$unsettled->uuid.'/resolve-unsettled')
            ->assertOk()
            ->assertJsonPath('data.status', 'captured_unsettled')
            ->assertJsonPath('data.unsettled_resolved_at', fn ($value) => is_string($value) && $value !== '')
            ->assertJsonPath('data.unsettled_resolution_note', null);

        // Second resolution is rejected.
        $this->postJson('/api/v1/backoffice/payments/intents/'.$unsettled->uuid.'/resolve-unsettled')
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_refund_state');
    });

    it('requires an explicit note or full refund before resolving an unsettled intent', function () {
        Sanctum::actingAs($this->cashier);
        [$unsettled] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id, '24000.00');

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/backoffice/payments/intents/'.$unsettled->uuid.'/resolve-unsettled')
            ->assertStatus(409)
            ->assertJsonPath('code', 'invalid_refund_state');

        $this->postJson('/api/v1/backoffice/payments/intents/'.$unsettled->uuid.'/resolve-unsettled', [
            'resolution_note' => 'Verified manual reconciliation with provider',
        ])
            ->assertOk()
            ->assertJsonPath('data.unsettled_resolution_note', 'Verified manual reconciliation with provider')
            ->assertJsonPath('data.unsettled_resolved_by_user_id', $this->admin->id);

        // Manager may read but not resolve unsettled or manual refund.
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/v1/backoffice/payments/intents/'.$unsettled->uuid.'/resolve-unsettled', [
            'resolution_note' => 'Nope',
        ])->assertForbidden();
    });

    it('moves unsupported partial refunds to manual_refund_required and lets only admin resolve manually', function () {
        Sanctum::actingAs($this->cashier);
        [$intent] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        Sanctum::actingAs($this->manager);
        $created = refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '12000.00',
            'reason' => 'Spilled drink',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'manual_refund_required')
            ->assertJsonPath('data.resolution_mode', null)
            ->assertJsonPath('data.failure_code', 'partial_refund_unsupported');

        $refundUuid = (string) $created->json('data.uuid');

        $this->postJson('/api/v1/backoffice/payments/refunds/'.$refundUuid.'/resolve-manual', [
            'manual_reference' => 'MTR-RF-001',
            'manual_settled_at' => '2026-12-25T10:00:00Z',
            'manual_note' => 'Refund via dashboard',
        ])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/backoffice/payments/refunds/'.$refundUuid.'/resolve-manual', [
            'manual_reference' => 'MTR-RF-001',
            'manual_settled_at' => '2026-12-25T10:00:00Z',
            'manual_note' => 'Refund via dashboard',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.resolution_mode', 'manual')
            ->assertJsonPath('data.manual_reference', 'MTR-RF-001')
            ->assertJsonPath('data.manual_settled_by_user_id', $this->admin->id)
            ->assertJsonPath('data.manual_note', 'Refund via dashboard');

        // Terminal manual refund cannot be resolved or changed again.
        $this->postJson('/api/v1/backoffice/payments/refunds/'.$refundUuid.'/resolve-manual', [
            'manual_reference' => 'MTR-RF-002',
            'manual_settled_at' => '2026-12-25T10:05:00Z',
        ])->assertStatus(409)->assertJsonPath('code', 'invalid_refund_state');

        // Partial succeeded reconciles rollup to partially_refunded.
        $this->getJson('/api/v1/backoffice/payments/intents/'.$intent->uuid)
            ->assertOk()
            ->assertJsonPath('data.refund_status', 'partially_refunded')
            ->assertJsonPath('data.refund_succeeded_total', '12000.00');
    });

    it('validates refund request payload, item ownership, quantity and item amount sum', function () {
        Sanctum::actingAs($this->cashier);
        [$intent, $order] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);
        $item = $order->items()->firstOrFail();

        Sanctum::actingAs($this->admin);

        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'invalid',
            'amount' => 'abc',
            'reason' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['refund_type', 'amount', 'reason']);

        // Sum of items must equal refund amount.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '6000.00',
            'reason' => 'Item sum mismatch',
            'items' => [[
                'order_item_id' => $item->id,
                'quantity' => 1,
                'amount' => '5000.00',
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        // Quantity cannot exceed ordered quantity.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '12000.00',
            'reason' => 'Too many items',
            'items' => [[
                'order_item_id' => $item->id,
                'quantity' => (int) $item->quantity + 1,
                'amount' => '12000.00',
            ]],
        ])->assertStatus(409)->assertJsonPath('code', 'refund_item_exceeds_quantity');

        // Order item must belong to the settled order.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '5000.00',
            'reason' => 'Foreign item',
            'items' => [[
                'order_item_id' => 999999,
                'quantity' => 1,
                'amount' => '5000.00',
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        // Valid item partial refund (goes manual on sandbox) persists items.
        $created = refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '6000.00',
            'reason' => 'Valid item refund',
            'items' => [[
                'order_item_id' => $item->id,
                'quantity' => 1,
                'amount' => '6000.00',
            ]],
        ])->assertCreated()->assertJsonPath('data.status', 'manual_refund_required');

        expect($created->json('data.items'))->toHaveCount(1)
            ->and($created->json('data.items.0.quantity'))->toBe(1)
            ->and($created->json('data.items.0.amount'))->toBe('6000.00');

        // Cumulative refunded item quantity over active refunds is bounded.
        refundFlowPost($this, $intent->uuid, [
            'refund_type' => 'partial',
            'amount' => '5000.00',
            'reason' => 'Second item refund',
            'items' => [[
                'order_item_id' => $item->id,
                'quantity' => 1,
                'amount' => '5000.00',
            ]],
        ])->assertStatus(409)->assertJsonPath('code', 'refund_item_exceeds_quantity');
    });

    it('refuses missing Idempotency-Key and non-UUID keys', function () {
        Sanctum::actingAs($this->cashier);
        [$intent] = refundFlowSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/refunds', [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'No key',
        ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $this->withHeader('Idempotency-Key', 'not-a-uuid')
            ->postJson('/api/v1/backoffice/payments/intents/'.$intent->uuid.'/refunds', [
                'refund_type' => 'full',
                'amount' => '25000.00',
                'reason' => 'Bad key',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
        $this->flushHeaders();
    });
});
