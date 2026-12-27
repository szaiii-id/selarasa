<?php

use App\Models\OutletPaymentSetting;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    config()->set('payments.channels.va_enabled', true);
    config()->set('payments.channels.ewallet_enabled', true);
    config()->set('payments.channels.card_3ds_enabled', true);
    config()->set('payments.providers.midtrans', [
        'default_webhook_profile' => 'midtrans_default',
        'base_url' => 'https://api.sandbox.midtrans.com',
        'snap_base_url' => 'https://app.sandbox.midtrans.com',
        'is_production' => false,
    ]);
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => 'SB-Mid-server-TEST',
        'client_key' => 'SB-Mid-client-TEST',
        'signature_secret_key' => 'midtrans-signature-secret',
        'acquirer' => null,
    ]);

    OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail()->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'midtrans',
        'credential_profile_key' => 'midtrans_default',
    ]);

    $this->makeLink = function (): array {
        Sanctum::actingAs($this->admin);
        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/backoffice/payment-links', [
                'sales_channel_id' => $this->channel->id,
                'expected_grand_total' => '25000.00',
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
                'allowed_channels' => ['va', 'ewallet', 'card_3ds'],
            ])->assertCreated();
        $this->flushHeaders();

        return [(string) $response->json('data.token'), PaymentLink::query()->findOrFail((int) $response->json('data.id'))];
    };
});

it('creates Midtrans VA, e-wallet deeplink and Snap card redirects using the official HTTP contracts', function () {
    Http::fake(function (Request $request) {
        $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

        if (str_ends_with($request->url(), '/snap/v1/transactions')) {
            expect($request->hasHeader('Authorization'))->toBeTrue()
                ->and($body['enabled_payments'])->toBe(['credit_card'])
                ->and($body['credit_card']['secure'])->toBeTrue();

            return Http::response([
                'token' => 'snap-token-1',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-1',
            ], 201);
        }

        if (str_ends_with($request->url(), '/v2/charge')) {
            $type = $body['payment_type'];
            if ($type === 'bank_transfer') {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'trx-va-1',
                    'transaction_status' => 'pending',
                    'payment_type' => 'bank_transfer',
                    'va_numbers' => [['bank' => 'bca', 'va_number' => '1234567890']],
                    'expiry_time' => now('Asia/Jakarta')->addDay()->format('Y-m-d H:i:s'),
                ]);
            }
            if ($type === 'gopay') {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'trx-ew-1',
                    'transaction_status' => 'pending',
                    'payment_type' => 'gopay',
                    'actions' => [
                        ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/gopay/qr'],
                        ['name' => 'deeplink-redirect', 'url' => 'https://simulator.sandbox.midtrans.com/gopay/deeplink'],
                    ],
                    'expiry_time' => now('Asia/Jakarta')->addMinutes(15)->format('Y-m-d H:i:s'),
                ]);
            }
        }

        return Http::response([], 500);
    });

    [$token] = ($this->makeLink)();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'va', 'provider' => 'bca'])
        ->assertCreated()
        ->assertJsonPath('data.instruction_payload.va_number', '1234567890')
        ->assertJsonPath('data.channel_provider', 'bca');
    $this->flushHeaders();

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'ewallet', 'provider' => 'gopay'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'active_intent_exists');
    $this->flushHeaders();

    // Expire first intent locally to switch channel.
    DB::table('payment_intents')->where('payment_method', 'va')->update([
        'status' => PaymentIntent::STATUS_EXPIRED,
        'failure_reason' => 'test_switch',
        'updated_at' => now(),
    ]);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'ewallet', 'provider' => 'gopay'])
        ->assertCreated()
        ->assertJsonPath('data.instruction_payload.deeplink_url', 'https://simulator.sandbox.midtrans.com/gopay/deeplink');
    $this->flushHeaders();

    DB::table('payment_intents')->where('payment_method', 'ewallet')->update([
        'status' => PaymentIntent::STATUS_EXPIRED,
        'failure_reason' => 'test_switch',
        'updated_at' => now(),
    ]);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'card_3ds'])
        ->assertCreated()
        ->assertJsonPath('data.instruction_payload.redirect_url', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-1');
    $this->flushHeaders();
});

it('rejects provider redirect URLs outside the allowlist and leaves the intent failed', function () {
    config()->set('payments.channels.allowed_redirect_hosts', ['app.sandbox.midtrans.com']);

    Http::fake([
        '*/snap/v1/transactions' => Http::response([
            'token' => 'evil',
            'redirect_url' => 'https://evil.example/phish',
        ], 201),
    ]);

    [$token, $link] = ($this->makeLink)();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/public/pay/'.$token.'/intents', ['channel' => 'card_3ds'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_gateway_url');
    $this->flushHeaders();

    $intent = PaymentIntent::query()->where('payment_link_id', $link->id)->firstOrFail();
    expect($intent->status)->toBe(PaymentIntent::STATUS_FAILED)
        ->and($intent->failure_reason)->toBe('invalid_gateway_url')
        ->and($intent->instruction_payload)->toBeNull();
});
