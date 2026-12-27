<?php

declare(strict_types=1);

use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentValidationException;
use App\Exceptions\RefundRestockException;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Payment\MixedPaymentService;
use App\Services\Payment\PaymentWebhookService;
use App\Services\Payment\RefundRestockService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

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

try {
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '25s'");

    $action = (string) $payload['action'];

    $result = match ($action) {
        'add_manual_leg' => (static function () use ($payload): array {
            try {
                $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
                $user = User::query()->findOrFail((string) $payload['user_id']);
                $result = app(MixedPaymentService::class)->addPayment(
                    $shift,
                    (int) $payload['order_id'],
                    $payload['data'],
                    (string) $payload['idempotency_key'],
                    $user,
                );

                return [
                    'status' => 201,
                    'order_status' => $result['order']->status,
                    'remaining_amount' => (string) $result['order']->remaining_amount,
                    'open_drawer' => (bool) $result['open_drawer'],
                ];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (PaymentValidationException $exception) {
                return ['status' => 422, 'code' => $exception->code()];
            } catch (ConflictHttpException $exception) {
                return ['status' => 409, 'code' => 'conflict', 'message' => $exception->getMessage()];
            }
        })(),

        'create_qris' => (static function () use ($payload): array {
            try {
                $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
                $user = User::query()->findOrFail((string) $payload['user_id']);
                $result = app(MixedPaymentService::class)->addPayment(
                    $shift,
                    (int) $payload['order_id'],
                    ['payment_method' => 'qris_dynamic', 'amount' => $payload['amount']],
                    (string) $payload['idempotency_key'],
                    $user,
                );

                return [
                    'status' => 201,
                    'intent_uuid' => $result['active_payment_intent']?->uuid,
                    'order_status' => $result['order']->status,
                ];
            } catch (PaymentIntentConflictException $exception) {
                return ['status' => 409, 'code' => $exception->code()];
            } catch (PaymentValidationException $exception) {
                return ['status' => 422, 'code' => $exception->code()];
            } catch (ConflictHttpException $exception) {
                return ['status' => 409, 'code' => 'conflict', 'message' => $exception->getMessage()];
            }
        })(),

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

            app(PaymentWebhookService::class)->process($request, 'sandbox', 'sandbox_default');

            $intent = PaymentIntent::query()
                ->where('merchant_order_id', $payload['merchant_order_id'])
                ->first();

            return [
                'status' => 200,
                'intent_status' => $intent?->status,
                'order_status' => $intent?->order_id !== null
                    ? Order::query()->whereKey($intent->order_id)->value('status')
                    : null,
            ];
        })(),

        'retry_restock' => (static function () use ($payload): array {
            try {
                $actor = User::query()->findOrFail((string) $payload['actor_id']);
                $item = app(RefundRestockService::class)->retry(
                    (int) $payload['outlet_id'],
                    (int) $payload['item_id'],
                    $actor,
                );

                return ['status' => 200, 'item_status' => $item->status];
            } catch (RefundRestockException $exception) {
                return ['status' => $exception->statusCode(), 'code' => $exception->code()];
            } catch (ConflictHttpException $exception) {
                return ['status' => 409, 'code' => 'conflict', 'message' => $exception->getMessage()];
            }
        })(),

        default => ['status' => 400, 'code' => 'unknown_action'],
    };
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
