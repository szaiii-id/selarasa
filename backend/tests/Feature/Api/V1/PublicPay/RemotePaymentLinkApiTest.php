<?php

use App\DTOs\Payment\PaymentSettlementOutcome;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OutletIngredient;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Models\StockMovement;
use App\Services\Payment\PaymentIntentSettlementService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function remoteLinkWebhook($test, array $payload): TestResponse
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
    ];

    return $test->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], $server, $raw);
}

beforeEach(function () {
    $this->setUpOrderApiWorld();

    config()->set('payments.channels.va_enabled', true);
    config()->set('payments.channels.ewallet_enabled', true);
    config()->set('payments.channels.card_3ds_enabled', true);
    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail()->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
    ]);

    $this->createRemoteLink = function (array $overrides = []) {
        Sanctum::actingAs($this->admin);

        return $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/backoffice/payment-links', array_merge([
                'sales_channel_id' => $this->channel->id,
                'expected_grand_total' => '25000.00',
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
                'allowed_channels' => ['va', 'ewallet', 'card_3ds'],
                'customer_label' => 'Budi',
                'fulfillment_mode' => 'preorder',
                'suppress_kds' => false,
            ], $overrides));
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('handles e-wallet deeplink and card 3DS challenge -> accept with masked metadata and dispute audit', function () {
    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', [
            'channel' => 'ewallet',
            'provider' => 'gopay',
        ])->assertCreated()
        ->assertJsonPath('data.payment_method', 'ewallet')
        ->assertJsonPath('data.channel_provider', 'gopay')
        ->assertJsonPath('data.instruction_payload.deeplink_url', fn ($v) => is_string($v) && str_starts_with($v, 'https://'));
    $this->flushHeaders();
    $wallet = PaymentIntent::query()->where('payment_method', 'ewallet')->firstOrFail();

    remoteLinkWebhook($this, [
        'event_id' => 'evt-wallet-1',
        'event_type' => 'payment.captured',
        'order_id' => $wallet->merchant_order_id,
        'transaction_id' => $wallet->external_payment_id,
        'gross_amount' => '25000.00',
    ])->assertOk();

    expect($wallet->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED)
        ->and(PaymentLink::query()->firstOrFail()->status)->toBe(PaymentLink::STATUS_PAID);

    // Second order for card challenge flow.
    $cardLink = ($this->createRemoteLink)(['customer_label' => 'Siti']);
    $this->flushHeaders();
    $cardToken = (string) $cardLink->json('data.token');
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$cardToken.'/intents', ['channel' => 'card_3ds'])
        ->assertCreated()
        ->assertJsonPath('data.payment_method', 'card_3ds')
        ->assertJsonPath('data.instruction_payload.redirect_url', fn ($v) => is_string($v) && str_contains($v, '/snap/'));
    $this->flushHeaders();
    $card = PaymentIntent::query()->where('payment_method', 'card_3ds')->firstOrFail();

    remoteLinkWebhook($this, [
        'event_id' => 'evt-card-review-1',
        'event_type' => 'payment.capture_review',
        'order_id' => $card->merchant_order_id,
        'transaction_id' => $card->external_payment_id ?? 'SBX-CARD-1',
        'gross_amount' => '25000.00',
        'fraud_status' => 'challenge',
        'masked_card' => '481111-1114',
        'card_type' => 'credit',
        'bank' => 'bca',
        'approval_code' => 'Approval-123',
    ])->assertOk();

    $card->refresh();
    expect($card->status)->toBe(PaymentIntent::STATUS_PENDING_REVIEW)
        ->and($card->fraud_status)->toBe('challenge')
        ->and($card->captured_amount)->toBeNull()
        ->and($card->captured_at)->toBeNull()
        ->and($card->masked_card)->toBe('481111-1114')
        ->and($card->card_type)->toBe('credit')
        ->and($card->card_bank)->toBe('bca')
        ->and($card->approval_code)->toBe('Approval-123')
        ->and(PaymentChannelEvent::query()->where('event_type', 'fds_challenge')->count())->toBe(1);

    // DB guard: pending_review may never hold capture fields.
    expect(fn () => DB::transaction(fn () => DB::table('payment_intents')->where('id', $card->id)->update([
        'captured_amount' => '25000.00',
        'updated_at' => now(),
    ])))->toThrow(QueryException::class);

    remoteLinkWebhook($this, [
        'event_id' => 'evt-card-accept-1',
        'event_type' => 'payment.captured',
        'order_id' => $card->merchant_order_id,
        'transaction_id' => $card->external_payment_id ?? 'SBX-CARD-1',
        'gross_amount' => '25000.00',
        'fraud_status' => 'accept',
        'masked_card' => '481111-1114',
        'card_type' => 'credit',
        'bank' => 'bca',
        'approval_code' => 'Approval-123',
    ])->assertOk();

    $card->refresh();
    $cardOrder = Order::query()->findOrFail($card->settled_order_id);

    expect($card->status)->toBe(PaymentIntent::STATUS_SETTLED)
        ->and($card->fraud_status)->toBe('accept')
        ->and($card->captured_amount)->toBe('25000.00')
        ->and($cardOrder->status)->toBe(Order::STATUS_COMPLETED)
        ->and(OrderPayment::query()->where('order_id', $cardOrder->id)->firstOrFail()->card_last4)->toBe('1114')
        ->and(PaymentChannelEvent::query()->where('event_type', 'fds_accepted')->count())->toBe(1);

    // Chargeback marks dispute open and appends an audit event.
    remoteLinkWebhook($this, [
        'event_id' => 'evt-card-chargeback-1',
        'event_type' => 'payment.chargeback',
        'order_id' => $card->merchant_order_id,
        'transaction_id' => $card->external_payment_id ?? 'SBX-CARD-1',
        'gross_amount' => '25000.00',
    ])->assertOk();

    expect($card->fresh()->dispute_status)->toBe('open')
        ->and(PaymentChannelEvent::query()->where('event_type', 'chargeback_received')->count())->toBe(1);
});

it('expires links, schedules remote reconciliation, reissues with a new token and cancels awaiting orders', function () {
    $created = ($this->createRemoteLink)(['ttl_minutes' => 1]);
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'va', 'provider' => 'bca'])
        ->assertCreated();
    $this->flushHeaders();
    $intent = PaymentIntent::query()->where('payment_link_id', $linkId)->firstOrFail();

    Carbon::setTestNow(now()->addMinutes(2));

    Artisan::call('payment:intents:expire');
    expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);

    Artisan::call('payment:reconcile-remote');
    expect(PaymentLink::query()->findOrFail($linkId)->status)->toBe(PaymentLink::STATUS_EXPIRED)
        ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED);

    $this->getJson('/api/v1/public/pay/'.$token)
        ->assertOk()
        ->assertJsonPath('data.status', 'expired');

    Sanctum::actingAs($this->admin);
    $reissued = $this->postJson('/api/v1/backoffice/payment-links/'.$linkId.'/reissue', ['ttl_minutes' => 60])
        ->assertCreated()
        ->assertJsonPath('data.status', 'active');
    $newToken = (string) $reissued->json('data.token');
    $newId = (int) $reissued->json('data.id');

    expect($newId)->not->toBe($linkId)
        ->and($newToken)->not->toBe($token)
        ->and(PaymentLink::query()->whereKey($newId)->value('token_hash'))->toBe(hash('sha256', $newToken));

    $second = ($this->createRemoteLink)(['customer_label' => 'Cancel me']);
    $this->flushHeaders();
    $secondId = (int) $second->json('data.id');
    $secondToken = (string) $second->json('data.token');
    Sanctum::actingAs($this->admin);
    $this->postJson('/api/v1/backoffice/payment-links/'.$secondId.'/cancel', ['reason' => 'Customer batal'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $secondLink = PaymentLink::query()->findOrFail($secondId);
    expect(Order::query()->findOrFail($secondLink->order_id)->status)->toBe(Order::STATUS_CANCELLED);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$secondToken.'/intents', ['channel' => 'va', 'provider' => 'bca'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'link_not_active');
    $this->flushHeaders();
});

it('defers stock in a savepoint on remote completion and lets BO retry the deduction', function () {
    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'ewallet', 'provider' => 'shopeepay'])
        ->assertCreated();
    $this->flushHeaders();
    $intent = PaymentIntent::query()->where('payment_link_id', $linkId)->firstOrFail();

    OutletIngredient::query()
        ->where('outlet_id', $this->outlet->id)
        ->where('raw_material_id', $this->material->id)
        ->update(['stock_qty' => '0.0000']);

    remoteLinkWebhook($this, [
        'event_id' => 'evt-stock-defer-1',
        'event_type' => 'payment.captured',
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id,
        'gross_amount' => '25000.00',
    ])->assertOk();

    $order = Order::query()->findOrFail($intent->fresh()->settled_order_id);

    expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED)
        ->and($order->status)->toBe(Order::STATUS_COMPLETED)
        ->and($order->inventory_deduction_status)->toBe('deferred')
        ->and($order->sync_review_status)->toBe('needs_review')
        ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0)
        ->and(PaymentChannelEvent::query()->where('event_type', 'stock_deferred')->count())->toBe(1);

    OutletIngredient::query()
        ->where('outlet_id', $this->outlet->id)
        ->where('raw_material_id', $this->material->id)
        ->update(['stock_qty' => '100.0000']);

    Sanctum::actingAs($this->admin);
    $this->postJson('/api/v1/backoffice/orders/'.$order->id.'/retry-stock')
        ->assertOk()
        ->assertJsonPath('data.inventory_deduction_status', 'posted')
        ->assertJsonPath('data.sync_review_status', 'none');

    expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
        ->and(PaymentChannelEvent::query()->where('event_type', 'stock_deduction_posted')->count())->toBe(1);

    // Idempotent retry does not produce another SALE_OUT.
    $this->postJson('/api/v1/backoffice/orders/'.$order->id.'/retry-stock')->assertOk();
    expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);
});

it('routes VA refunds to manual bank transfer and e-wallet/card refunds through the remote gateway', function () {
    // VA order + manual refund.
    $vaLinkResponse = ($this->createRemoteLink)();
    $this->flushHeaders();
    $vaToken = (string) $vaLinkResponse->json('data.token');
    $vaLinkId = (int) $vaLinkResponse->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$vaToken.'/intents', ['channel' => 'va', 'provider' => 'bni'])
        ->assertCreated();
    $this->flushHeaders();
    $vaIntent = PaymentIntent::query()->where('payment_link_id', $vaLinkId)->firstOrFail();

    remoteLinkWebhook($this, [
        'event_id' => 'evt-va-refund-1',
        'event_type' => 'payment.captured',
        'order_id' => $vaIntent->merchant_order_id,
        'transaction_id' => $vaIntent->external_payment_id,
        'gross_amount' => '25000.00',
    ])->assertOk();

    Sanctum::actingAs($this->admin);
    $manual = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/backoffice/payments/intents/'.$vaIntent->uuid.'/refunds', [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Pesanan dibatalkan',
        ])->assertCreated()
        ->assertJsonPath('data.status', 'manual_refund_required')
        ->assertJsonPath('data.refund_routing', 'manual')
        ->assertJsonPath('data.payment_method', 'va')
        ->assertJsonPath('data.channel_provider', 'bni');
    $this->flushHeaders();

    $refundUuid = (string) $manual->json('data.uuid');
    expect(PaymentChannelEvent::query()->where('event_type', 'manual_refund_routed')->count())->toBe(1);

    $this->postJson('/api/v1/backoffice/payments/refunds/'.$refundUuid.'/resolve-manual', [
        'manual_reference' => 'TRF-BANK-001',
        'manual_settled_at' => now()->toIso8601String(),
    ])->assertOk()
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.resolution_mode', 'manual');

    // E-wallet order + API refund.
    $walletLinkResponse = ($this->createRemoteLink)();
    $this->flushHeaders();
    $walletToken = (string) $walletLinkResponse->json('data.token');
    $walletLinkId = (int) $walletLinkResponse->json('data.id');
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$walletToken.'/intents', ['channel' => 'ewallet', 'provider' => 'gopay'])
        ->assertCreated();
    $this->flushHeaders();
    $walletIntent = PaymentIntent::query()->where('payment_link_id', $walletLinkId)->firstOrFail();

    remoteLinkWebhook($this, [
        'event_id' => 'evt-wallet-refund-1',
        'event_type' => 'payment.captured',
        'order_id' => $walletIntent->merchant_order_id,
        'transaction_id' => $walletIntent->external_payment_id,
        'gross_amount' => '25000.00',
    ])->assertOk();

    Sanctum::actingAs($this->admin);
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/backoffice/payments/intents/'.$walletIntent->uuid.'/refunds', [
            'refund_type' => 'full',
            'amount' => '25000.00',
            'reason' => 'Refund e-wallet',
        ])->assertCreated()
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.resolution_mode', 'api')
        ->assertJsonPath('data.refund_routing', 'gateway')
        ->assertJsonPath('data.channel_provider', 'gopay');
    $this->flushHeaders();
});

it('protects pending_review card challenges from link expiry, cancel, reissue and public cancel', function () {
    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'card_3ds'])
        ->assertCreated();
    $this->flushHeaders();
    $intent = PaymentIntent::query()->where('payment_link_id', $linkId)->firstOrFail();
    $link = PaymentLink::query()->findOrFail($linkId);

    remoteLinkWebhook($this, [
        'event_id' => 'evt-pending-review-guard-1',
        'event_type' => 'payment.capture_review',
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id ?? 'SBX-CARD-GUARD',
        'gross_amount' => '25000.00',
        'fraud_status' => 'challenge',
        'masked_card' => '481111-1114',
    ])->assertOk();

    expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING_REVIEW);

    Carbon::setTestNow(now()->addDays(2));

    // Public read and scheduler sweep must leave link active + pending_review intact.
    $this->getJson('/api/v1/public/pay/'.$token)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentLink::STATUS_ACTIVE)
        ->assertJsonPath('data.active_intent.status', PaymentIntent::STATUS_PENDING_REVIEW);
    Artisan::call('payment:reconcile-remote');

    expect($link->fresh()->status)->toBe(PaymentLink::STATUS_ACTIVE)
        ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING_REVIEW);

    Sanctum::actingAs($this->admin);
    $this->postJson('/api/v1/backoffice/payment-links/'.$linkId.'/cancel', ['reason' => 'Guard test'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'payment_link_has_pending_review_intent');
    $this->postJson('/api/v1/backoffice/payment-links/'.$linkId.'/reissue', ['ttl_minutes' => 60])
        ->assertStatus(409)
        ->assertJsonPath('code', 'payment_link_has_pending_review_intent');
    $this->flushHeaders();

    $this->postJson('/api/v1/public/pay/'.$token.'/intents/'.$intent->uuid.'/cancel')
        ->assertStatus(409)
        ->assertJsonPath('code', 'payment_intent_pending_review');

    expect($link->fresh()->status)->toBe(PaymentLink::STATUS_ACTIVE)
        ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING_REVIEW);

    // Provider accept still completes the unchanged active link.
    remoteLinkWebhook($this, [
        'event_id' => 'evt-pending-review-guard-accept',
        'event_type' => 'payment.captured',
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id ?? 'SBX-CARD-GUARD',
        'gross_amount' => '25000.00',
        'fraud_status' => 'accept',
        'masked_card' => '481111-1114',
    ])->assertOk();

    expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED)
        ->and($link->fresh()->status)->toBe(PaymentLink::STATUS_PAID)
        ->and(Order::query()->findOrFail($link->order_id)->status)->toBe(Order::STATUS_COMPLETED);
});

it('adds no-store, noindex and no-referrer headers to public pay successes, errors and PCI rejections', function () {
    $invalid = $this->getJson('/api/v1/public/pay/invalid-token')->assertNotFound();
    assertPublicPayHeaders($invalid);
    expect((string) $invalid->headers->get('Cache-Control'))->toContain('no-store');

    $rejected = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/invalid-token/intents', [
            'channel' => 'card_3ds',
            'items' => [['CARD_NUMBER' => '4111111111111111']],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'raw_card_data_forbidden');
    assertPublicPayHeaders($rejected);

    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');

    $ok = $this->getJson('/api/v1/public/pay/'.$token)->assertOk();
    assertPublicPayHeaders($ok);
});

it('rejects raw card fields recursively and case-insensitively before token lookup without echoing values', function () {
    $pan = '4111111111111111';

    $direct = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/invalid-token/intents', [
            'channel' => 'card_3ds',
            'pan' => $pan,
            'cvv' => '123',
            'expiry' => '12/30',
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'raw_card_data_forbidden')
        ->assertJsonPath('message', 'Data kartu tidak boleh dikirim ke server.');
    expect((string) $direct->getContent())->not->toContain($pan)->not->toContain('123');

    $nested = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/invalid-token/intents', [
            'channel' => 'card_3ds',
            'items' => [['CARD_NUMBER' => $pan]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'raw_card_data_forbidden');
    expect((string) $nested->getContent())->not->toContain($pan);

    $query = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/invalid-token/intents?cvv=123', ['channel' => 'card_3ds'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'raw_card_data_forbidden');
    expect((string) $query->getContent())->not->toContain('123');
});

it('never exposes internal ids in public link and intent responses after settlement', function () {
    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'ewallet', 'provider' => 'gopay'])
        ->assertCreated();
    $this->flushHeaders();
    $intent = PaymentIntent::query()->where('payment_link_id', $linkId)->firstOrFail();

    remoteLinkWebhook($this, [
        'event_id' => 'evt-no-internal-id-1',
        'event_type' => 'payment.captured',
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id,
        'gross_amount' => '25000.00',
    ])->assertOk();

    $responses = [
        $this->getJson('/api/v1/public/pay/'.$token)->assertOk(),
        $this->getJson('/api/v1/public/pay/'.$token.'/intents/'.$intent->uuid)->assertOk()->assertJsonMissingPath('data.settled_order_id'),
        $this->getJson('/api/v1/public/pay/'.$token.'/intents/'.$intent->uuid.'/status')->assertOk()->assertJsonMissingPath('data.settled_order_id'),
    ];

    foreach ($responses as $response) {
        $keys = recursiveResponseKeys($response->json('data'));
        foreach (['order_id', 'settled_order_id', 'outlet_id', 'payment_link_id', 'created_by', 'token_hash', 'created_by_user_id', 'cashier_shift_id'] as $forbidden) {
            expect($keys)->not->toContain($forbidden);
        }
    }
});

it('filters disabled channel flags from public allowed_channels without mutating stored link channels', function () {
    $created = ($this->createRemoteLink)(['allowed_channels' => ['va', 'ewallet']]);
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    config()->set('payments.channels.ewallet_enabled', false);

    $this->getJson('/api/v1/public/pay/'.$token)
        ->assertOk()
        ->assertJsonPath('data.allowed_channels', ['va'])
        ->assertJsonPath('data.channels.0.method', 'va');

    expect(PaymentLink::query()->findOrFail($linkId)->allowed_channels)->toContain('ewallet');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'ewallet', 'provider' => 'gopay'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'channel_disabled');

    config()->set('payments.channels.ewallet_enabled', true);

    $this->getJson('/api/v1/public/pay/'.$token)
        ->assertOk()
        ->assertJsonPath('data.allowed_channels', ['va', 'ewallet']);
});

it('rejects reissue for captured or unsettled intents and converts delayed superseded settlement to captured_unsettled', function () {
    $created = ($this->createRemoteLink)();
    $this->flushHeaders();
    $created->assertCreated();
    $token = (string) $created->json('data.token');
    $linkId = (int) $created->json('data.id');

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'va', 'provider' => 'bca'])
        ->assertCreated();
    $this->flushHeaders();

    $intent = PaymentIntent::query()->where('payment_link_id', $linkId)->firstOrFail();
    $link = PaymentLink::query()->findOrFail($linkId);

    DB::table('payment_intents')->where('id', $intent->id)->update([
        'status' => PaymentIntent::STATUS_CAPTURED,
        'captured_amount' => '25000.00',
        'captured_at' => now(),
        'version' => DB::raw('version + 1'),
        'updated_at' => now(),
    ]);

    Carbon::setTestNow(now()->addDays(2));

    Sanctum::actingAs($this->admin);
    $this->postJson('/api/v1/backoffice/payment-links/'.$linkId.'/reissue', ['ttl_minutes' => 60])
        ->assertStatus(409)
        ->assertJsonPath('code', 'payment_link_has_captured_intent');

    $this->getJson('/api/v1/public/pay/'.$token)
        ->assertOk()
        ->assertJsonPath('data.status', PaymentLink::STATUS_EXPIRED);

    $superseding = PaymentLink::query()->create([
        'outlet_id' => $link->outlet_id,
        'order_id' => $link->order_id,
        'token_hash' => hash('sha256', Str::random(64)),
        'status' => PaymentLink::STATUS_ACTIVE,
        'amount' => $link->amount,
        'allowed_channels' => $link->allowed_channels,
        'fulfillment_mode' => $link->fulfillment_mode,
        'expires_at' => now()->addHour(),
        'created_by' => $this->admin->id,
    ]);

    $outcome = app(PaymentIntentSettlementService::class)->settleCapturedIntent((int) $intent->id);

    expect($outcome->outcome)->toBe(PaymentSettlementOutcome::OUTCOME_UNSETTLED)
        ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
        ->and($intent->fresh()->unsettled_reason)->toBe('payment_link_expired')
        ->and(Order::query()->findOrFail($link->order_id)->status)->toBe(Order::STATUS_AWAITING_REMOTE_PAYMENT)
        ->and(OrderPayment::query()->where('order_id', $link->order_id)->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_id', 'order:'.$link->order_id)->count())->toBe(0)
        ->and(PaymentChannelEvent::query()
            ->where('payment_intent_id', $intent->id)
            ->where('event_type', 'late_settlement_captured')
            ->count())->toBe(1)
        ->and($superseding->fresh()->status)->toBe(PaymentLink::STATUS_ACTIVE);

    $this->postJson('/api/v1/backoffice/payment-links/'.$linkId.'/reissue', ['ttl_minutes' => 60])
        ->assertStatus(409)
        ->assertJsonPath('code', 'payment_link_has_captured_intent');
});

function assertPublicPayHeaders(TestResponse $response): void
{
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $response->assertHeader('Pragma', 'no-cache');
    $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $response->assertHeader('Referrer-Policy', 'no-referrer');
}

/**
 * @return list<string>
 */
function recursiveResponseKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $item) {
        if (is_string($key)) {
            $keys[] = $key;
        }
        if (is_array($item)) {
            $keys = [...$keys, ...recursiveResponseKeys($item)];
        }
    }

    return array_values(array_unique($keys));
}
