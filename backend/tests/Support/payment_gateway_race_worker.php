<?php

declare(strict_types=1);

use App\DTOs\CloseShiftData;
use App\DTOs\Payment\ChargeResult;
use App\Exceptions\OpenBillConflictException;
use App\Exceptions\PaymentGatewayValidationException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentRefundConflictException;
use App\Exceptions\PaymentWebhookException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\Payment\PaymentIntentService;
use App\Services\Payment\PaymentMdrRateService;
use App\Services\Payment\PaymentRefundService;
use App\Services\Payment\PaymentWebhookService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Child process for PaymentGatewayConcurrencyTest.
 *
 * Boots the application in its own process and executes one payment gateway
 * operation with short lock/statement timeouts. Prints a single JSON line.
 */
$payload = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (! is_array($payload)) {
    fwrite(STDERR, "Missing worker payload.\n");
    exit(2);
}

foreach ($payload['env'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Carbon::setTestNow(Carbon::parse($payload['now']));

config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
config()->set('payments.profiles.sandbox_default', [
    'provider' => 'sandbox',
    'server_key' => 'sandbox-server-key',
    'client_key' => 'sandbox-client-key',
    'webhook_secret' => 'sandbox-webhook-secret',
]);
config()->set('payments.profiles.midtrans_default', [
    'provider' => 'midtrans',
    'server_key' => 'SB-Mid-server-RACE',
    'client_key' => 'SB-Mid-client-RACE',
    'acquirer' => null,
]);

try {
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '25s'");

    $action = (string) $payload['action'];

    $result = match ($action) {
        'webhook_captured' => (static function () use ($payload): array {
            $rawBody = json_encode([
                'event_id' => $payload['event_id'],
                'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
                'order_id' => $payload['merchant_order_id'],
                'transaction_id' => $payload['transaction_id'],
                'gross_amount' => $payload['gross_amount'],
                'status' => 'settlement',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            $request = Request::create('/api/v1/webhooks/payments/sandbox/sandbox_default', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $rawBody, 'sandbox-webhook-secret'),
            ], $rawBody);

            try {
                app(PaymentWebhookService::class)->process($request, 'sandbox', 'sandbox_default');

                return ['status' => 200];
            } catch (PaymentWebhookException $exception) {
                return ['status' => $exception->statusCode(), 'code' => 'webhook_error'];
            }
        })(),

        'pos_cancel' => (static function () use ($payload): array {
            try {
                $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
                $user = User::query()->findOrFail((string) $payload['user_id']);
                $intent = app(PaymentIntentService::class)->cancel($shift, (string) $payload['intent_uuid'], $user);

                return ['status' => 200, 'intent_status' => $intent->status];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (ConflictHttpException $exception) {
                return ['status' => 409, 'code' => 'conflict'];
            }
        })(),

        'close_shift' => (static function () use ($payload): array {
            try {
                $data = CloseShiftData::fromArray([
                    'expected_version' => (int) $payload['expected_version'],
                    'closing_balance' => '0.00',
                    'pin_code' => '123456',
                    'idempotency_key' => $payload['idempotency_key'],
                ]);

                $result = app(CashierShiftService::class)->closeShift(
                    (int) $payload['shift_id'],
                    (string) $payload['user_id'],
                    $data,
                );

                return ['status' => 200, 'shift_status' => $result->shift->status];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (ShiftVersionConflictException $exception) {
                return ['status' => 409, 'code' => 'version_conflict'];
            } catch (ConflictHttpException $exception) {
                return ['status' => 409, 'code' => 'conflict'];
            }
        })(),

        'manual_open_bill_settle' => (static function () use ($payload): array {
            try {
                $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
                $bill = OpenBill::query()->findOrFail((int) $payload['bill_id']);
                $actor = User::query()->findOrFail((string) $payload['actor_id']);

                $order = app(OpenBillSettleService::class)->settle(
                    $shift,
                    $bill,
                    (int) $payload['expected_version'],
                    (string) $payload['expected_grand_total'],
                    null,
                    [[
                        'payment_method' => 'cash',
                        'amount' => (string) $payload['expected_grand_total'],
                        'cash_received' => '100000.00',
                    ]],
                    (string) $payload['idempotency_key'],
                    $actor,
                );

                return ['status' => 201, 'order_id' => (int) $order->id];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (OpenBillConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (ShiftVersionConflictException) {
                return ['status' => 409, 'code' => 'version_conflict'];
            } catch (ValidationException) {
                return ['status' => 422, 'code' => 'validation_failed'];
            }
        })(),

        'refund_create' => (static function () use ($payload): array {
            try {
                $actor = User::query()->findOrFail((string) $payload['actor_id']);
                $result = app(PaymentRefundService::class)->create(
                    (int) $payload['outlet_id'],
                    (string) $payload['intent_uuid'],
                    $payload['data'],
                    (string) $payload['idempotency_key'],
                    $actor,
                );

                return [
                    'status' => 201,
                    'uuid' => $result->refund->uuid,
                    'refund_status' => $result->refund->status,
                ];
            } catch (PaymentRefundConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (PaymentGatewayValidationException $exception) {
                return ['status' => 422, 'code' => $exception->code()];
            } catch (ValidationException) {
                return ['status' => 422, 'code' => 'validation_failed'];
            }
        })(),

        'txb_complete' => (static function () use ($payload): array {
            $intent = PaymentIntent::query()->findOrFail((int) $payload['intent_id']);
            $charge = new ChargeResult(
                externalPaymentId: (string) $payload['external_payment_id'],
                qrString: (string) $payload['qr_string'],
                qrImageUrl: null,
                providerExpiresAt: new DateTimeImmutable($payload['provider_expires_at']),
            );

            $service = app(PaymentIntentService::class);
            $method = new ReflectionMethod($service, 'completeChargeTxB');
            $method->setAccessible(true);
            /** @var PaymentIntent $updated */
            $updated = $method->invoke($service, (int) $intent->id, $charge, null, null);

            return ['status' => 200, 'intent_status' => $updated->status];
        })(),

        'mdr_create' => (static function () use ($payload): array {
            try {
                $actor = User::query()->findOrFail((string) $payload['actor_id']);
                $rate = app(PaymentMdrRateService::class)->create(
                    $payload['data'],
                    (int) $payload['outlet_id'],
                    $actor,
                );

                return ['status' => 201, 'id' => (int) $rate->id];
            } catch (PaymentGatewayValidationException $exception) {
                return ['status' => 422, 'code' => $exception->code()];
            } catch (ValidationException) {
                return ['status' => 422, 'code' => 'validation_failed'];
            }
        })(),

        default => ['status' => 400, 'code' => 'unknown_action'],
    };
} catch (QueryException $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'sql_state' => $exception->errorInfo[0] ?? null,
    ];
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
