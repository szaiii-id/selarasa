<?php

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMdrRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function settlementWebhook($test, array $payload)
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return $test->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
    ], $raw);
}

function settlementCreateAndSettle($test, int $channelId, int $variantId): array
{
    $created = $test->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/api/v1/pos/payment-intents', [
            'source_type' => 'direct_checkout',
            'sales_channel_id' => $channelId,
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
        ])->assertCreated();
    $test->flushHeaders();

    $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

    settlementWebhook($test, [
        'event_id' => 'evt-'.Str::lower(Str::random(8)),
        'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id,
        'gross_amount' => '25000.00',
        'status' => 'settlement',
    ])->assertOk();

    $intent->refresh();

    return [$intent, Order::query()->findOrFail($intent->settled_order_id)];
}

beforeEach(function () {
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

    PaymentMdrRate::query()->create([
        'outlet_id' => $this->outlet->id,
        'provider' => 'sandbox',
        'payment_method' => 'qris',
        'min_amount' => '0.00',
        'max_amount' => null,
        'percent_rate' => '0.7000',
        'fixed_fee' => '0.00',
        'fee_bearer' => 'merchant',
        'effective_from' => now()->subDay(),
        'created_by_user_id' => $this->admin->id,
    ]);

    $this->url = '/api/v1/backoffice/payments/settlements';
    $this->registerManager = assignOutlet($this->manager);
});

function settlementCsv(array $rows): UploadedFile
{
    $lines = ['merchant_order_id,external_payment_id,gross_amount,mdr_amount,net_amount,settled_at'];

    foreach ($rows as $row) {
        $lines[] = implode(',', [
            $row['order_id'],
            $row['external_payment_id'] ?? '',
            $row['gross'],
            $row['mdr'],
            $row['net'],
            $row['settled_at'] ?? '2026-12-25 10:00:00',
        ]);
    }

    return UploadedFile::fake()->createWithContent('payout-2026-12-25.csv', implode("\n", $lines)."\n");
}

describe('settlement import RBAC & validation', function () {

    it('restricts reads to admin/manager and writes to admin', function () {
        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/backoffice/payments/settlements')->assertForbidden();
        $this->post($this->url, [])->assertForbidden();

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/payments/settlements')->assertForbidden();

        Sanctum::actingAs($this->registerManager);
        $this->getJson('/api/v1/backoffice/payments/settlements')->assertOk();
        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => settlementCsv([]),
        ], ['Accept' => 'application/json'])->assertForbidden();
    });

    it('validates upload fields, rejects empty or malformed CSV and duplicate files', function () {
        Sanctum::actingAs($this->admin);

        $this->post($this->url, [
            'provider' => 'unknown',
            'settlement_date' => '25-12-2026',
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => UploadedFile::fake()->createWithContent('empty.csv', "merchant_order_id,gross_amount\n"),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => UploadedFile::fake()->createWithContent('bad.csv', "foo,bar\n1,2\n"),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $file = settlementCsv([[
            'order_id' => 'UNKNOWN-ORDER',
            'gross' => '25000.00',
            'mdr' => '175.00',
            'net' => '24825.00',
        ]]);

        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => $file,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => settlementCsv([[
                'order_id' => 'UNKNOWN-ORDER',
                'gross' => '25000.00',
                'mdr' => '175.00',
                'net' => '24825.00',
            ]]),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
    });

    it('rejects mutations on an inactive outlet for admin', function () {
        Sanctum::actingAs($this->admin);
        $inactive = Outlet::factory()->inactive()->create();

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->post($this->url, [
                'provider' => 'sandbox',
                'settlement_date' => '2026-12-25',
                'file' => settlementCsv([[
                    'order_id' => 'X',
                    'gross' => '1000.00',
                    'mdr' => '7.00',
                    'net' => '993.00',
                ]]),
            ], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'outlet_inactive');

        $this->withHeader('X-Outlet-Id', (string) $inactive->id)
            ->getJson($this->url)
            ->assertOk();
    });
});

describe('settlement reconciliation matching', function () {

    it('matches a settled intent, fills actual_mdr_amount and totals the batch', function () {
        Sanctum::actingAs($this->cashier);
        [$intent, $order] = settlementCreateAndSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        $payment = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();

        expect($intent->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($intent->estimated_mdr_amount)->toBe('175.00')
            ->and($payment->mdr_amount)->toBe('175.00')
            ->and($payment->net_settlement_amount)->toBe('24825.00')
            ->and($intent->actual_mdr_amount)->toBeNull();

        Sanctum::actingAs($this->admin);

        $response = $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => settlementCsv([[
                'order_id' => $intent->merchant_order_id,
                'external_payment_id' => $intent->external_payment_id,
                'gross' => '25000.00',
                'mdr' => '175.00',
                'net' => '24825.00',
            ]]),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.matched_count', 1)
            ->assertJsonPath('data.mismatch_count', 0)
            ->assertJsonPath('data.provider_gross_total', '25000.00')
            ->assertJsonPath('data.provider_mdr_total', '175.00')
            ->assertJsonPath('data.provider_net_total', '24825.00')
            ->assertJsonPath('data.lines.0.match_status', 'matched')
            ->assertJsonPath('data.lines.0.payment_intent_id', $intent->id);

        expect($intent->fresh()->actual_mdr_amount)->toBe('175.00');
    });

    it('classifies amount mismatch, mdr mismatch, missing in POS and missing in provider', function () {
        Sanctum::actingAs($this->cashier);

        [$first, $firstOrder] = settlementCreateAndSettle($this, (int) $this->channel->id, (int) $this->variant->id);
        [$second] = settlementCreateAndSettle($this, (int) $this->channel->id, (int) $this->variant->id);
        [$third] = settlementCreateAndSettle($this, (int) $this->channel->id, (int) $this->variant->id);
        [$fourth] = settlementCreateAndSettle($this, (int) $this->channel->id, (int) $this->variant->id);

        // First: amount mismatch, second: mdr mismatch, third: matched, fourth absent -> missing_in_provider.
        // The "missing in provider" window is computed for the settlement
        // date in the outlet timezone, so derive it from the captured day
        // instead of hardcoding a calendar date (the intents are captured
        // relative to now()).
        $settlementDate = now($this->outlet->timezone)->toDateString();
        Sanctum::actingAs($this->admin);

        $batch = $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => $settlementDate,
            'file' => settlementCsv([
                [
                    'order_id' => $first->merchant_order_id,
                    'gross' => '24000.00',
                    'mdr' => '168.00',
                    'net' => '23832.00',
                ],
                [
                    'order_id' => $second->merchant_order_id,
                    'gross' => '25000.00',
                    'mdr' => '150.00',
                    'net' => '24850.00',
                ],
                [
                    'order_id' => $third->merchant_order_id,
                    'gross' => '25000.00',
                    'mdr' => '175.00',
                    'net' => '24825.00',
                ],
                [
                    'order_id' => 'NOT-IN-POS',
                    'gross' => '10000.00',
                    'mdr' => '70.00',
                    'net' => '9930.00',
                ],
            ]),
        ], ['Accept' => 'application/json'])->assertCreated();

        $lines = collect($batch->json('data.lines'))->keyBy('merchant_order_id');

        expect($lines[$first->merchant_order_id]['match_status'])->toBe('amount_mismatch')
            ->and($lines[$second->merchant_order_id]['match_status'])->toBe('mdr_mismatch')
            ->and($lines[$third->merchant_order_id]['match_status'])->toBe('matched')
            ->and($lines['NOT-IN-POS']['match_status'])->toBe('missing_in_pos')
            ->and($lines[$fourth->merchant_order_id]['match_status'])->toBe('missing_in_provider')
            ->and($batch->json('data.matched_count'))->toBe(1)
            ->and($batch->json('data.mismatch_count'))->toBe(4);

        expect($first->fresh()->actual_mdr_amount)->toBeNull()
            ->and($second->fresh()->actual_mdr_amount)->toBeNull()
            ->and($third->fresh()->actual_mdr_amount)->toBe('175.00')
            ->and($fourth->fresh()->actual_mdr_amount)->toBeNull();
    });

    it('lists settlement batches with provider filter for manager', function () {
        Sanctum::actingAs($this->admin);
        $this->post($this->url, [
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'file' => settlementCsv([[
                'order_id' => 'ANY',
                'gross' => '1000.00',
                'mdr' => '7.00',
                'net' => '993.00',
            ]]),
        ], ['Accept' => 'application/json'])->assertCreated();

        Sanctum::actingAs($this->registerManager);

        $this->getJson($this->url.'?provider=sandbox')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.provider', 'sandbox')
            ->assertJsonPath('data.0.lines.0.match_status', 'missing_in_pos');

        $this->getJson($this->url.'?provider=midtrans')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    });
});
