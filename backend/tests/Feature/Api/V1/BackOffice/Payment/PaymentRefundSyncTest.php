<?php

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\ChargeResult;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\WebhookVerificationResult;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Services\Payment\PaymentRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function syncFakeGateway(bool $supportsRetry, bool $supportsPartial, callable $fetch, callable $refund): object
{
    return new class($supportsRetry, $supportsPartial, $fetch, $refund) implements GatewayClientInterface
    {
        public int $fetchCalls = 0;

        public int $refundCalls = 0;

        /** @var list<RefundRequest> */
        public array $refundRequests = [];

        public function __construct(
            public bool $supportsRetry,
            public bool $supportsPartial,
            public $fetchHandler,
            public $refundHandler,
        ) {}

        public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool
        {
            return $this->supportsRetry;
        }

        public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool
        {
            return $this->supportsPartial;
        }

        public function createQrisCharge(CreateChargeRequest $request): ChargeResult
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
            $this->refundRequests[] = $request;

            return ($this->refundHandler)($request);
        }

        public function fetchRefundStatus(
            string $merchantOrderId,
            string $refundKey,
            ?string $providerRefundId,
            string $credentialProfileKey,
        ): RefundResult {
            $this->fetchCalls++;

            return ($this->fetchHandler)($refundKey, $providerRefundId);
        }

        public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult
        {
            throw new LogicException('Not used.');
        }
    };
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'Asia/Makassar'));
    $this->setUpOrderApiWorld();
    assignOutlet($this->admin);
    assignOutlet($this->manager);

    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    // Expose world IDs through a small public object passed to helpers.
    $this->syncContext = new class($this->cashierShift, $this->cashier, $this->admin, $this->outlet, $this->channel, $this->variant)
    {
        public function __construct(
            public $shift,
            public $cashier,
            public $admin,
            public $outlet,
            public $channel,
            public $variant,
        ) {}
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

function syncHelperCreateIntent(object $context, string $status, string $capturedAmount = '25000.00', ?int $orderId = null): PaymentIntent
{
    $uuid = (string) Str::uuid();

    return PaymentIntent::query()->create([
        'uuid' => $uuid,
        'outlet_id' => $context->outlet->id,
        'cashier_shift_id' => $context->shift->id,
        'created_by_user_id' => $context->cashier->id,
        'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
        'provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'payment_method' => 'qris',
        'merchant_order_id' => 'SR-SYNC-'.strtoupper(Str::random(10)),
        'external_payment_id' => 'EXT-'.strtoupper(Str::random(10)),
        'amount' => $capturedAmount,
        'captured_amount' => $capturedAmount,
        'snapshot_version' => 1,
        'pricing_snapshot' => ['snapshot_version' => 1, 'pricing' => []],
        'cart_snapshot' => ['items' => []],
        'idempotency_key' => $uuid,
        'request_fingerprint' => hash('sha256', $uuid),
        'status' => $status,
        'expires_at' => now()->addMinutes(5),
        'captured_at' => now(),
        'settled_at' => $status === PaymentIntent::STATUS_SETTLED ? now() : null,
        'settled_order_id' => $orderId,
    ]);
}

function syncHelperCreateRefund(object $context, PaymentIntent $intent, string $status, string $amount = '25000.00', string $type = PaymentRefund::TYPE_FULL, ?string $providerRefundId = null): PaymentRefund
{
    return PaymentRefund::query()->create([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $intent->outlet_id,
        'payment_intent_id' => $intent->id,
        'order_id' => $intent->settled_order_id,
        'provider' => $intent->provider,
        'refund_type' => $type,
        'amount' => $amount,
        'reason' => 'Sync fixture refund',
        'status' => $status,
        'resolution_mode' => null,
        'refund_key' => 'RF-SYNC-'.strtoupper(Str::random(12)),
        'provider_refund_id' => $providerRefundId,
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', Str::random(32)),
        'requested_by_user_id' => $context->admin->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

describe('payment:refunds:sync anti double-refund', function () {

    it('always checks provider status first and never resends when idempotent retry is unsupported', function () {
        $context = $this->syncContext;
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED);
        $refund = syncHelperCreateRefund($context, $intent, PaymentRefund::STATUS_PROCESSING);

        $fake = syncFakeGateway(
            false,
            false,
            fn () => new RefundResult(RefundResult::STATUS_PROCESSING, failureCode: 'awaiting'),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($fake->fetchCalls)->toBe(1)
            ->and($fake->refundCalls)->toBe(0);

        $refund->refresh();
        expect($refund->status)->toBe(PaymentRefund::STATUS_PROCESSING)
            ->and($refund->sync_attempts)->toBe(1)
            ->and($refund->last_synced_at)->not->toBeNull()
            ->and($refund->failure_code)->toBe('awaiting');

        // not_found still does not resend when retry is not idempotent.
        $fake->fetchHandler = fn () => new RefundResult(RefundResult::STATUS_NOT_FOUND);
        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($fake->refundCalls)->toBe(0);
        $refund->refresh();
        expect($refund->status)->toBe(PaymentRefund::STATUS_PROCESSING)
            ->and($refund->failure_code)->toBe('refund_not_found_no_idempotent_retry')
            ->and($refund->sync_attempts)->toBe(2);
    });

    it('resends refund with the same refund_key only when status is not_found and retry is supported', function () {
        $context = $this->syncContext;
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED);
        $refund = syncHelperCreateRefund($context, $intent, PaymentRefund::STATUS_PROCESSING);

        $fake = syncFakeGateway(
            true,
            true,
            fn () => new RefundResult(RefundResult::STATUS_NOT_FOUND),
            fn (RefundRequest $request) => new RefundResult(
                RefundResult::STATUS_SUCCEEDED,
                providerRefundId: 'MID-RF-1',
            ),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($fake->fetchCalls)->toBe(1)
            ->and($fake->refundCalls)->toBe(1)
            ->and($fake->refundRequests[0]->refundKey)->toBe($refund->refund_key)
            ->and($fake->refundRequests[0]->merchantOrderId)->toBe($intent->merchant_order_id);

        $refund->refresh();
        expect($refund->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
            ->and($refund->resolution_mode)->toBe(PaymentRefund::RESOLUTION_API)
            ->and($refund->provider_refund_id)->toBe('MID-RF-1')
            ->and($refund->succeeded_at)->not->toBeNull()
            ->and($refund->sync_attempts)->toBe(1);
    });

    it('resolves succeeded from status lookup without sending another refund', function () {
        $context = $this->syncContext;
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED);
        $refund = syncHelperCreateRefund($context, $intent, PaymentRefund::STATUS_PROCESSING);

        $fake = syncFakeGateway(
            true,
            true,
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED, providerRefundId: 'MID-RF-2'),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($fake->fetchCalls)->toBe(1)
            ->and($fake->refundCalls)->toBe(0);

        $refund->refresh();
        expect($refund->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
            ->and($refund->resolution_mode)->toBe(PaymentRefund::RESOLUTION_API)
            ->and($refund->provider_refund_id)->toBe('MID-RF-2');
    });

    it('claims stale requested rows into processing and applies provider failure', function () {
        $context = $this->syncContext;
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED);
        $stale = syncHelperCreateRefund($context, $intent, PaymentRefund::STATUS_REQUESTED);
        $fresh = syncHelperCreateRefund($context, syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED), PaymentRefund::STATUS_REQUESTED);

        DB::table('payment_refunds')->where('id', $stale->id)->update([
            'updated_at' => now()->subMinutes(5),
        ]);

        $fake = syncFakeGateway(
            false,
            false,
            fn () => new RefundResult(RefundResult::STATUS_FAILED, failureCode: 'provider_refund_denied'),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($fake->fetchCalls)->toBe(1)
            ->and($fake->refundCalls)->toBe(0);

        $stale->refresh();
        expect($stale->status)->toBe(PaymentRefund::STATUS_FAILED)
            ->and($stale->resolution_mode)->toBeNull()
            ->and($stale->failure_code)->toBe('provider_refund_denied')
            ->and($stale->sync_attempts)->toBe(1);

        expect($fresh->fresh()->status)->toBe(PaymentRefund::STATUS_REQUESTED)
            ->and($fresh->fresh()->sync_attempts)->toBe(0);
    });

    it('escalates long-running processing refunds to manual_refund_required after the SLA', function () {
        $context = $this->syncContext;
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED);
        $refund = syncHelperCreateRefund($context, $intent, PaymentRefund::STATUS_PROCESSING);

        $fake = syncFakeGateway(
            false,
            false,
            fn () => new RefundResult(RefundResult::STATUS_PROCESSING),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        Carbon::setTestNow(now()->addHours(25));
        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        $refund->refresh();
        expect($refund->status)->toBe(PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED)
            ->and($refund->resolution_mode)->toBeNull()
            ->and($refund->failure_code)->toBe('processing_sla_exceeded')
            ->and($fake->refundCalls)->toBe(0);

        // Manual-required rows are no longer picked by the processing scan.
        $this->artisan('payment:refunds:sync')->assertExitCode(0);
        expect($fake->fetchCalls)->toBe(1);
    });
});

describe('refund capability dispatch', function () {

    it('sends partial refunds through the API when the acquirer supports them', function () {
        $context = $this->syncContext;
        $order = Order::factory()->create([
            'outlet_id' => $context->outlet->id,
            'cashier_shift_id' => $context->shift->id,
            'cashier_user_id' => $context->cashier->id,
            'sales_channel_id' => $context->channel->id,
        ]);
        $intent = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED, '25000.00', $order->id);
        $admin = $context->admin;

        $fake = syncFakeGateway(
            true,
            true,
            fn () => new RefundResult(RefundResult::STATUS_NOT_FOUND),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED, providerRefundId: 'MID-PARTIAL-1'),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $result = app(PaymentRefundService::class)->create(
            (int) $context->outlet->id,
            $intent->uuid,
            [
                'refund_type' => 'partial',
                'amount' => '12000.00',
                'reason' => 'Partial supported',
            ],
            (string) Str::uuid(),
            $admin,
        );

        expect($result->refund->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
            ->and($result->refund->resolution_mode)->toBe(PaymentRefund::RESOLUTION_API)
            ->and($result->refund->provider_refund_id)->toBe('MID-PARTIAL-1')
            ->and($fake->refundCalls)->toBe(1);
    });

    it('moves partial refunds to manual_refund_required without HTTP when partial API is unsupported', function () {
        $context = $this->syncContext;
        $order = Order::factory()->create([
            'outlet_id' => $context->outlet->id,
            'cashier_shift_id' => $context->shift->id,
            'cashier_user_id' => $context->cashier->id,
            'sales_channel_id' => $context->channel->id,
        ]);
        $settled = syncHelperCreateIntent($context, PaymentIntent::STATUS_SETTLED, '25000.00', $order->id);
        $fake = syncFakeGateway(
            true,
            false,
            fn () => new RefundResult(RefundResult::STATUS_NOT_FOUND),
            fn () => new RefundResult(RefundResult::STATUS_SUCCEEDED),
        );
        $this->app->instance(GatewayClientInterface::class, $fake);

        $result = app(PaymentRefundService::class)->create(
            (int) $context->outlet->id,
            $settled->uuid,
            [
                'refund_type' => 'partial',
                'amount' => '10000.00',
                'reason' => 'Partial unsupported',
            ],
            (string) Str::uuid(),
            $context->admin,
        );

        expect($result->refund->status)->toBe(PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED)
            ->and($result->refund->resolution_mode)->toBeNull()
            ->and($result->refund->failure_code)->toBe('partial_refund_unsupported')
            ->and($fake->refundCalls)->toBe(0)
            ->and($fake->fetchCalls)->toBe(0);
    });
});
