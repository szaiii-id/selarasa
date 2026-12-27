<?php

use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\RemoteChargeRequest;
use App\DTOs\Payment\RemoteChargeResult;
use App\Models\Order;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Services\Payment\PaymentRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function ewalletRefundFakeGateway(callable $refund): RemoteChannelGatewayInterface
{
    return new class($refund) implements RemoteChannelGatewayInterface
    {
        public int $refundCalls = 0;

        public function __construct(private $refundHandler) {}

        public function createVaCharge(RemoteChargeRequest $request): RemoteChargeResult
        {
            throw new LogicException('Not used.');
        }

        public function createEwalletCharge(RemoteChargeRequest $request): RemoteChargeResult
        {
            throw new LogicException('Not used.');
        }

        public function createSnapCardTransaction(RemoteChargeRequest $request): RemoteChargeResult
        {
            throw new LogicException('Not used.');
        }

        public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
        {
            throw new LogicException('Not used.');
        }

        public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
        {
            throw new LogicException('Not used.');
        }

        public function refund(RefundRequest $request): RefundResult
        {
            $this->refundCalls++;

            return ($this->refundHandler)($request);
        }

        public function fetchRefundStatus(
            string $merchantOrderId,
            string $refundKey,
            ?string $providerRefundId,
            string $credentialProfileKey,
        ): RefundResult {
            throw new LogicException('Not used.');
        }
    };
}

function ewalletRefundIntent(int $outletId, int $shiftId, string $cashierId, int $channelId): PaymentIntent
{
    $order = Order::factory()->create([
        'outlet_id' => $outletId,
        'cashier_shift_id' => $shiftId,
        'cashier_user_id' => $cashierId,
        'sales_channel_id' => $channelId,
    ]);
    $uuid = (string) Str::uuid();

    return PaymentIntent::query()->create([
        'uuid' => $uuid,
        'outlet_id' => $outletId,
        'cashier_shift_id' => $shiftId,
        'created_by_user_id' => $cashierId,
        'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
        'order_id' => $order->id,
        'is_shift_bound' => true,
        'provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'payment_method' => PaymentIntent::METHOD_EWALLET,
        'channel_provider' => 'gopay',
        'merchant_order_id' => 'SR-EWRF-'.strtoupper(Str::random(10)),
        'external_payment_id' => 'EXT-EWRF-'.strtoupper(Str::random(10)),
        'amount' => '25000.00',
        'captured_amount' => '25000.00',
        'snapshot_version' => 1,
        'pricing_snapshot' => ['snapshot_version' => 1, 'pricing' => []],
        'cart_snapshot' => ['items' => []],
        'idempotency_key' => $uuid,
        'request_fingerprint' => hash('sha256', $uuid),
        'status' => PaymentIntent::STATUS_SETTLED,
        'expires_at' => now()->addMinutes(5),
        'captured_at' => now(),
        'settled_at' => now(),
    ]);
}

beforeEach(function () {
    $this->setUpOrderApiWorld();
    assignOutlet($this->admin);
});

it('routes non-retryable e-wallet refund rejections to manual_refund_required', function (string $failureCode) {
    $intent = ewalletRefundIntent((int) $this->outlet->id, (int) $this->cashierShift->id, $this->cashier->id, (int) $this->channel->id);
    $fake = ewalletRefundFakeGateway(fn () => new RefundResult(
        RefundResult::STATUS_FAILED,
        failureCode: $failureCode,
        failureMessage: 'Refund automatic window is unavailable.',
    ));
    $this->app->instance(RemoteChannelGatewayInterface::class, $fake);

    $result = app(PaymentRefundService::class)->create(
        (int) $this->outlet->id,
        $intent->uuid,
        [
            'refund_type' => PaymentRefund::TYPE_FULL,
            'amount' => '25000.00',
            'reason' => 'Refund e-wallet non-retryable',
        ],
        (string) Str::uuid(),
        $this->admin,
    );

    $manualEvent = PaymentChannelEvent::query()
        ->where('payment_intent_id', $intent->id)
        ->where('event_type', PaymentChannelEvent::TYPE_MANUAL_REFUND_ROUTED)
        ->latest('id')
        ->first();

    expect($result->refund->status)->toBe(PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED)
        ->and($result->refund->failure_code)->toBe($failureCode)
        ->and($fake->refundCalls)->toBe(1)
        ->and($manualEvent)->not->toBeNull()
        ->and($manualEvent?->payload['reason'] ?? null)->toBe('ewallet_refund_manual');
})->with(['midtrans_412', 'midtrans_414', 'refund_window_expired']);

it('keeps e-wallet 5xx and timeout refund outcomes in processing without manual routing', function () {
    $intent = ewalletRefundIntent((int) $this->outlet->id, (int) $this->cashierShift->id, $this->cashier->id, (int) $this->channel->id);
    $fake = ewalletRefundFakeGateway(fn () => new RefundResult(
        RefundResult::STATUS_PROCESSING,
        failureCode: 'http_503',
        failureMessage: 'Provider temporarily unavailable.',
    ));
    $this->app->instance(RemoteChannelGatewayInterface::class, $fake);

    $result = app(PaymentRefundService::class)->create(
        (int) $this->outlet->id,
        $intent->uuid,
        [
            'refund_type' => PaymentRefund::TYPE_FULL,
            'amount' => '25000.00',
            'reason' => 'Refund e-wallet transient 5xx',
        ],
        (string) Str::uuid(),
        $this->admin,
    );

    expect($result->refund->status)->toBe(PaymentRefund::STATUS_PROCESSING)
        ->and($result->refund->failure_code)->toBe('http_503')
        ->and($fake->refundCalls)->toBe(1)
        ->and(PaymentChannelEvent::query()
            ->where('payment_intent_id', $intent->id)
            ->where('event_type', PaymentChannelEvent::TYPE_MANUAL_REFUND_ROUTED)
            ->count())->toBe(0);

    $timeoutIntent = ewalletRefundIntent((int) $this->outlet->id, (int) $this->cashierShift->id, $this->cashier->id, (int) $this->channel->id);
    $timeoutFake = ewalletRefundFakeGateway(fn () => throw new RuntimeException('Connection timed out'));
    $this->app->instance(RemoteChannelGatewayInterface::class, $timeoutFake);

    $timeout = app(PaymentRefundService::class)->create(
        (int) $this->outlet->id,
        $timeoutIntent->uuid,
        [
            'refund_type' => PaymentRefund::TYPE_FULL,
            'amount' => '25000.00',
            'reason' => 'Refund e-wallet timeout',
        ],
        (string) Str::uuid(),
        $this->admin,
    );

    expect($timeout->refund->status)->toBe(PaymentRefund::STATUS_PROCESSING)
        ->and($timeout->refund->failure_code)->toBe('provider_exception')
        ->and($timeoutFake->refundCalls)->toBe(1)
        ->and(PaymentChannelEvent::query()
            ->where('payment_intent_id', $timeoutIntent->id)
            ->where('event_type', PaymentChannelEvent::TYPE_MANUAL_REFUND_ROUTED)
            ->count())->toBe(0);
});
