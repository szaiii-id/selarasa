<?php

declare(strict_types=1);

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentChannelException;
use App\Models\PaymentEvent;
use App\Models\PaymentLink;
use App\Models\User;
use App\Services\Payment\PaymentIntentSettlementService;
use App\Services\Payment\PaymentLinkService;
use App\Services\Payment\PaymentWebhookService;
use App\Services\Payment\RemotePaymentIntentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

try {
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '25s'");

    $action = (string) $payload['action'];

    $result = match ($action) {
        'remote_initiate' => (static function () use ($payload): array {
            try {
                $link = PaymentLink::query()->findOrFail((int) $payload['link_id']);
                $outcome = app(RemotePaymentIntentService::class)->initiate(
                    $link,
                    (string) $payload['channel'],
                    (string) $payload['provider'],
                    (string) $payload['idempotency_key'],
                    null,
                );

                return ['status' => 201, 'intent_status' => $outcome['intent']->status, 'replayed' => $outcome['replayed']];
            } catch (PaymentChannelException $exception) {
                return ['status' => $exception->statusCode(), 'code' => $exception->code()];
            } catch (IdempotencyConflictException $exception) {
                return ['status' => 409, 'code' => 'idempotency_conflict'];
            }
        })(),

        'remote_webhook_captured' => (static function () use ($payload): array {
            $rawBody = json_encode([
                'event_id' => $payload['event_id'],
                'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
                'order_id' => $payload['merchant_order_id'],
                'transaction_id' => $payload['transaction_id'],
                'gross_amount' => $payload['gross_amount'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $request = Request::create('/api/v1/webhooks/payments/sandbox/sandbox_default', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $rawBody, 'sandbox-webhook-secret'),
            ], $rawBody);

            app(PaymentWebhookService::class)->process($request, 'sandbox', 'sandbox_default');

            return ['status' => 200];
        })(),

        'remote_cancel_link' => (static function () use ($payload): array {
            try {
                $link = PaymentLink::query()->findOrFail((int) $payload['link_id']);
                $actor = User::query()->findOrFail((string) $payload['actor_id']);
                $cancelled = app(PaymentLinkService::class)->cancel(
                    (int) $link->outlet_id,
                    (int) $link->id,
                    'Race cancel',
                    $actor,
                );

                return ['status' => 200, 'link_status' => $cancelled->status];
            } catch (PaymentChannelException $exception) {
                return ['status' => $exception->statusCode(), 'code' => $exception->code()];
            }
        })(),

        'remote_reissue_link' => (static function () use ($payload): array {
            try {
                $link = PaymentLink::query()->findOrFail((int) $payload['link_id']);
                $actor = User::query()->findOrFail((string) $payload['actor_id']);
                $reissued = app(PaymentLinkService::class)->reissue(
                    (int) $link->outlet_id,
                    (int) $link->id,
                    ['ttl_minutes' => 60],
                    $actor,
                );

                return [
                    'status' => 201,
                    'link_id' => (int) $reissued['link']->id,
                    'link_status' => $reissued['link']->status,
                ];
            } catch (PaymentChannelException $exception) {
                return ['status' => $exception->statusCode(), 'code' => $exception->code()];
            }
        })(),

        'remote_expire_links' => (static function (): array {
            $expired = app(PaymentLinkService::class)->expireDueLinks();

            return ['status' => 200, 'expired' => $expired];
        })(),

        'remote_settle_captured' => (static function () use ($payload): array {
            $outcome = app(PaymentIntentSettlementService::class)->settleCapturedIntent((int) $payload['intent_id']);

            return [
                'status' => 200,
                'outcome' => $outcome->outcome,
                'reason' => $outcome->reason,
            ];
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
