<?php

declare(strict_types=1);

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\SelfOrderException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillService;
use App\Services\SelfOrder\SelfOrderConfirmationService;
use App\Services\SelfOrder\SelfOrderService;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Child process for SelfOrderConcurrencyTest.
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

if (isset($payload['now']) && is_string($payload['now']) && $payload['now'] !== '') {
    Carbon::setTestNow(Carbon::parse($payload['now']));
}

try {
    if ($payload['mode'] === 'submit') {
        $qr = app(TableQrService::class)->findActiveByToken((string) $payload['qr_token']);
        $result = app(SelfOrderService::class)->submit(
            $qr,
            $payload['order_payload'],
            (string) $payload['idempotency_key'],
        );

        $result = [
            'status' => $result['replayed'] ? 200 : 201,
            'request_id' => (int) $result['request']->id,
            'request_code' => (string) $result['request']->request_code,
            'tracking_token' => $result['tracking_token'],
            'replayed' => $result['replayed'],
        ];
    } elseif ($payload['mode'] === 'confirm') {
        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $result = app(SelfOrderConfirmationService::class)->confirm(
            $shift,
            (int) $payload['request_id'],
            $actor,
            isset($payload['idempotency_key']) ? (string) $payload['idempotency_key'] : null,
        );

        $result = [
            'status' => 200,
            'request_status' => $result['request']->status,
            'open_bill_id' => $result['open_bill_id'],
            'round_no' => $result['open_bill_round_no'],
        ];
    } elseif ($payload['mode'] === 'reject') {
        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $result = app(SelfOrderConfirmationService::class)->reject(
            $shift,
            (int) $payload['request_id'],
            (string) $payload['reason'],
            $actor,
        );

        $result = [
            'status' => 200,
            'request_status' => $result['request']->status,
        ];
    } elseif ($payload['mode'] === 'equal_split') {
        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $bill = OpenBill::query()->findOrFail((int) $payload['bill_id']);
        $result = app(OpenBillService::class)->equalSplit(
            $shift,
            $bill,
            [
                'expected_version' => (int) $payload['expected_version'],
                'parts' => (int) ($payload['parts'] ?? 2),
            ],
            (string) $payload['idempotency_key'],
            $actor,
        );

        $result = [
            'status' => 200,
            'parent_bill_id' => (int) $result['parent_bill']->id,
            'share_count' => count($result['share_bills']),
        ];
    } elseif ($payload['mode'] === 'payment_intent') {
        $bill = DB::transaction(function () use ($payload): OpenBill {
            CashierShift::query()
                ->whereKey((int) $payload['shift_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $bill = OpenBill::query()
                ->whereKey((int) $payload['bill_id'])
                ->lockForUpdate()
                ->firstOrFail();

            PaymentIntent::query()->create([
                'uuid' => (string) Str::uuid(),
                'outlet_id' => (int) $bill->outlet_id,
                'cashier_shift_id' => (int) $payload['shift_id'],
                'created_by_user_id' => (string) $payload['actor_id'],
                'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
                'open_bill_id' => (int) $bill->id,
                'open_bill_version' => (int) $bill->version,
                'open_bill_fingerprint' => hash('sha256', 'self-order-race-bill-'.$bill->id),
                'provider' => PaymentIntent::PROVIDER_SANDBOX,
                'credential_profile_key' => 'sandbox_default',
                'payment_method' => PaymentIntent::METHOD_QRIS,
                'merchant_order_id' => 'SO-RACE-'.Str::upper(Str::random(16)),
                'amount' => '25000.00',
                'pricing_snapshot' => ['grand_total' => '25000.00'],
                'idempotency_key' => (string) Str::uuid(),
                'request_fingerprint' => hash('sha256', (string) Str::uuid()),
                'status' => (string) $payload['intent_status'],
                'version' => 0,
                'expires_at' => now()->addMinutes(10),
            ]);

            return $bill;
        });

        $result = [
            'status' => 201,
            'bill_id' => (int) $bill->id,
            'intent_status' => (string) $payload['intent_status'],
        ];
    } elseif ($payload['mode'] === 'revoke_qr') {
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $token = app(TableQrService::class)->revoke(
            (int) $payload['outlet_id'],
            (int) $payload['table_id'],
            isset($payload['reason']) ? (string) $payload['reason'] : null,
            $actor,
        );

        $result = [
            'status' => 200,
            'qr_status' => (string) $token->status,
        ];
    } elseif ($payload['mode'] === 'expire') {
        $exitCode = Artisan::call('self-order:expire-pending');

        $result = [
            'status' => $exitCode === 0 ? 200 : 500,
            'exit_code' => $exitCode,
            'output' => trim(Artisan::output()),
        ];
    } else {
        $result = ['status' => 400, 'message' => 'Unknown mode.'];
    }
} catch (SelfOrderException $exception) {
    $result = ['status' => $exception->httpStatus(), 'code' => $exception->code()];
} catch (OpenBillConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->code()];
} catch (ShiftVersionConflictException $exception) {
    $result = ['status' => 409, 'code' => ShiftVersionConflictException::CODE];
} catch (PaymentIntentConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->code()];
} catch (IdempotencyConflictException) {
    $result = ['status' => 409, 'code' => IdempotencyConflictException::CODE];
} catch (ValidationException $exception) {
    $result = ['status' => 422, 'errors' => $exception->errors()];
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
